<?php

namespace Tests\Feature;

use App\InvoiceExtractor;
use App\Jobs\AnalyzeInvoice;
use App\Models\InvoiceInboxItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceEmbeddedXmlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['invoices.fields.enabled' => true, 'invoices.ocr_url' => 'http://ocr:8080']);
        Http::preventStrayRequests();
    }

    private function invoiceXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
 xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100"
 xmlns:udt="urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100">
 <rsm:ExchangedDocument><ram:ID>XML-2026-100</ram:ID><ram:TypeCode>380</ram:TypeCode>
  <ram:IssueDateTime><udt:DateTimeString format="102">20261024</udt:DateTimeString></ram:IssueDateTime>
 </rsm:ExchangedDocument>
 <rsm:SupplyChainTradeTransaction>
  <ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>XML Lieferant GmbH</ram:Name></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>
  <ram:ApplicableHeaderTradeSettlement><ram:InvoiceCurrencyCode>EUR</ram:InvoiceCurrencyCode>
   <ram:BillingSpecifiedPeriod><ram:StartDateTime><udt:DateTimeString format="102">20261001</udt:DateTimeString></ram:StartDateTime></ram:BillingSpecifiedPeriod>
   <ram:SpecifiedTradePaymentTerms><ram:DueDateDateTime><udt:DateTimeString format="102">20261107</udt:DateTimeString></ram:DueDateDateTime></ram:SpecifiedTradePaymentTerms>
   <ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:TaxBasisTotalAmount>100.00</ram:TaxBasisTotalAmount>
    <ram:TaxTotalAmount currencyID="USD">99.99</ram:TaxTotalAmount><ram:TaxTotalAmount currencyID="EUR">19.00</ram:TaxTotalAmount>
    <ram:GrandTotalAmount>119.00</ram:GrandTotalAmount>
   </ram:SpecifiedTradeSettlementHeaderMonetarySummation>
  </ram:ApplicableHeaderTradeSettlement>
 </rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>
XML;
    }

    public function test_hybrid_invoice_uses_xml_without_calling_the_model_and_preserves_the_xml_source(): void
    {
        Storage::fake('invoice-inbox');
        $item = InvoiceInboxItem::factory()->create(['original_filename' => 'factur-x.pdf', 'mime_type' => 'application/pdf']);
        $xml = $this->invoiceXml();
        Http::fake(['http://ocr:8080/extract' => Http::response(['text' => '', 'method' => 'embedded-xml', 'embedded_xml' => base64_encode($xml)])]);

        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));

        $item->refresh();
        $this->assertSame('review', $item->status);
        $this->assertSame('ZUGFeRD / XML', $item->extraction_method);
        $this->assertSame($xml, $item->extracted_text);
        $this->assertSame('XML Lieferant GmbH', $item->suggested_data['supplier_name']);
        $this->assertSame('XML-2026-100', $item->suggested_data['reference']);
        $this->assertSame('100.00', $item->suggested_data['net_eur']);
        $this->assertSame('119.00', $item->suggested_data['gross_eur']);
        $this->assertSame('19.00', $item->suggested_data['vat_eur']);
        $this->assertSame('EUR', $item->suggested_data['source_currency']);
        $this->assertSame('2026-10-24', $item->suggested_data['issued_on']);
        $this->assertSame('2026-11-07', $item->suggested_data['payment_due_on']);
        $this->assertSame('2026-10-01', $item->suggested_data['service_on']);
        $this->assertArrayNotHasKey('_extraction', $item->suggested_data);
        $this->assertNull($item->document_approval_id);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidEmbeddedXml')]
    public function test_unreadable_embedded_only_responses_require_manual_review_instead_of_mapping_empty_text(?string $encoded): void
    {
        Storage::fake('invoice-inbox');
        $item = InvoiceInboxItem::factory()->create(['original_filename' => 'factur-x.pdf', 'mime_type' => 'application/pdf']);
        Http::fake(['http://ocr:8080/extract' => Http::response(['text' => '', 'method' => 'embedded-xml', 'embedded_xml' => $encoded])]);

        (new AnalyzeInvoice($item->id))->handle(app(InvoiceExtractor::class));

        $this->assertSame('failed', $item->fresh()->status);
        $this->assertNull($item->fresh()->document_approval_id);
        Http::assertSentCount(1);
    }

    public static function invalidEmbeddedXml(): array
    {
        return ['missing' => [null], 'invalid base64' => ['not-base64!'],
            'unrelated XML' => [base64_encode('<metadata/>')],
            'external entity' => [base64_encode('<!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///etc/passwd">]><Invoice>&x;</Invoice>')]];
    }

    public function test_ubl_tax_uses_the_invoice_currency_and_preserves_its_billing_period(): void
    {
        $xml = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"><ID>UBL-100</ID><DocumentCurrencyCode>USD</DocumentCurrencyCode>'
            .'<TaxTotal><TaxAmount currencyID="EUR">9.99</TaxAmount></TaxTotal><TaxTotal><TaxAmount currencyID="USD">20.00</TaxAmount></TaxTotal>'
            .'<InvoicePeriod><StartDate>2026-10-01</StartDate></InvoicePeriod></Invoice>';

        $result = app(InvoiceExtractor::class)->xml($xml);

        $this->assertSame('20.00', $result['vat_eur']);
        $this->assertSame('2026-10-01', $result['service_on']);
        Http::assertNothingSent();
    }
}
