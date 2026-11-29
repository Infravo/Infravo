<?php

namespace App;

use App\Models\ExternalServiceProvider;
use App\Models\InvoiceInboxItem;
use App\Models\Supplier;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class InvoiceExtractor
{
    /** @return array{method:string,text:string,data:array<string,mixed>} */
    public function extract(InvoiceInboxItem $item): array
    {
        if ($item->isEmailOriginal()) {
            $text = app(InvoiceEmail::class)->read($item);
            if (blank($text)) {
                throw ValidationException::withMessages(['original' => __('The e-mail contains no readable message text.')]);
            }

            return $this->mapText(__('Subject: :subject', ['subject' => $item->subject])."\n\n".$text, __('E-mail text'));
        }
        $path = $item->originalPath();
        if (strtolower(pathinfo($item->original_filename, PATHINFO_EXTENSION)) === 'eml') {
            return $this->mapText(app(InvoiceEmail::class)->parse($path), __('E-mail text'));
        }
        if (strtolower(pathinfo($item->original_filename, PATHINFO_EXTENSION)) === 'xml') {
            return ['method' => 'XML', 'text' => file_get_contents($path), 'data' => $this->xml(file_get_contents($path))];
        }
        $response = Http::connectTimeout(5)->timeout(70)->withOptions(['allow_redirects' => false])
            ->withToken((string) config('invoices.ocr_token'))->withBody(file_get_contents($path), $item->mime_type)
            ->post(rtrim(config('invoices.ocr_url'), '/').'/extract')->throw()->json();
        if (! is_array($response) || ! is_string($response['text'] ?? null)) {
            throw ValidationException::withMessages(['original' => __('The local OCR service returned no readable result.')]);
        }
        app(InvoiceAttachments::class)->store($item, $response);
        $warnings = empty($response['attachment_warnings']) ? [] : ['_attachment_warnings' => $response['attachment_warnings']];
        if (is_string($response['embedded_xml'] ?? null) && filled($response['embedded_xml'])) {
            try {
                $xml = base64_decode($response['embedded_xml'], true);
                if ($xml !== false) {
                    return ['method' => 'ZUGFeRD / XML', 'text' => $xml, 'data' => [...$this->xml($xml), ...$warnings]];
                }
            } catch (ValidationException) {
            }
        }
        if (($response['method'] ?? null) === 'embedded-xml') {
            throw ValidationException::withMessages(['original' => __('The embedded invoice XML could not be read safely. Please check the original.')]);
        }

        $method = ($response['method'] ?? null) === 'pdf-text' ? __('PDF text') : __('Local OCR');

        return $this->mapText($response['text'], $method, $warnings);
    }

    /** @param array<string,mixed> $warnings
     * @return array{method:string,text:string,data:array<string,mixed>}
     */
    private function mapText(string $text, string $method, array $warnings = []): array
    {
        $data = $this->text($text);
        if (config('invoices.fields.enabled')) {
            $mapping = app(InvoiceFieldMapper::class)->map($text);
            if ($mapping['status'] === 'complete') {
                $data = [...$mapping['data'], 'credit_note' => $data['credit_note'] ?? false];
                $method .= ' + '.$mapping['model'];
            }
            $data['_extraction'] = $mapping;
        }

        return ['method' => $method, 'text' => $text, 'data' => [...$data, ...$warnings]];
    }

    /** @return array<string,mixed> */
    public function xml(string $source): array
    {
        if (strlen($source) > config('invoices.max_kb') * 1024 || stripos($source, '<!DOCTYPE') !== false || stripos($source, '<!ENTITY') !== false) {
            throw ValidationException::withMessages(['original' => __('The XML file contains unsupported declarations.')]);
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $valid = $document->loadXML($source, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $valid || ! in_array($document->documentElement?->localName, ['Invoice', 'CrossIndustryInvoice', 'CreditNote'], true)) {
            throw ValidationException::withMessages(['original' => __('No supported XRechnung or ZUGFeRD invoice detected.')]);
        }
        $xpath = new DOMXPath($document);
        $value = static function (string $query) use ($xpath): ?string {
            $node = $xpath->query($query)?->item(0);

            return $node === null ? null : trim($node->textContent);
        };
        $cii = $document->documentElement->localName === 'CrossIndustryInvoice';
        $reference = $value($cii ? '//*[local-name()="ExchangedDocument"]/*[local-name()="ID"]' : '/*/*[local-name()="ID"]');
        $supplier = $value($cii ? '//*[local-name()="SellerTradeParty"]/*[local-name()="Name"]'
            : '//*[local-name()="AccountingSupplierParty"]//*[local-name()="PartyLegalEntity"]/*[local-name()="RegistrationName"]')
            ?? $value('//*[local-name()="AccountingSupplierParty"]//*[local-name()="PartyName"]/*[local-name()="Name"]');
        $issued = $value($cii ? '//*[local-name()="ExchangedDocument"]//*[local-name()="DateTimeString"]' : '/*/*[local-name()="IssueDate"]');
        $due = $value($cii ? '//*[local-name()="SpecifiedTradePaymentTerms"]//*[local-name()="DueDateDateTime"]/*[local-name()="DateTimeString"]' : '/*/*[local-name()="DueDate"]');
        $net = $value($cii ? '//*[local-name()="SpecifiedTradeSettlementHeaderMonetarySummation"]/*[local-name()="TaxBasisTotalAmount"]'
            : '//*[local-name()="LegalMonetaryTotal"]/*[local-name()="TaxExclusiveAmount"]');
        $gross = $value($cii ? '//*[local-name()="SpecifiedTradeSettlementHeaderMonetarySummation"]/*[local-name()="GrandTotalAmount"]'
            : '//*[local-name()="LegalMonetaryTotal"]/*[local-name()="TaxInclusiveAmount"]');
        $currency = $value($cii ? '//*[local-name()="ApplicableHeaderTradeSettlement"]/*[local-name()="InvoiceCurrencyCode"]' : '/*/*[local-name()="DocumentCurrencyCode"]');
        $vat = $value($cii ? '//*[local-name()="SpecifiedTradeSettlementHeaderMonetarySummation"]/*[local-name()="TaxTotalAmount"][not(@currencyID) or @currencyID=../../*[local-name()="InvoiceCurrencyCode"]]'
            : '/*/*[local-name()="TaxTotal"]/*[local-name()="TaxAmount"][not(@currencyID) or @currencyID=../../*[local-name()="DocumentCurrencyCode"]]');
        $service = $value($cii ? '//*[local-name()="ApplicableHeaderTradeSettlement"]/*[local-name()="BillingSpecifiedPeriod"]/*[local-name()="StartDateTime"]/*[local-name()="DateTimeString"]'
            : '/*/*[local-name()="InvoicePeriod"]/*[local-name()="StartDate"]');
        $credit = $document->documentElement->localName === 'CreditNote' || $value('//*[local-name()="ExchangedDocument"]/*[local-name()="TypeCode"]') === '381';

        $lines = [];
        foreach ($xpath->query($cii ? '//*[local-name()="IncludedSupplyChainTradeLineItem"]' : '/*/*[local-name()="InvoiceLine" or local-name()="CreditNoteLine"]') as $line) {
            if (count($lines) >= 100) {
                break;
            }
            $lineValue = static fn (string $query): ?string => ($node = $xpath->query($query, $line)?->item(0)) === null ? null : mb_substr(trim($node->textContent), 0, 500);
            $lines[] = ['name' => $lineValue('.//*[local-name()="Item"]/*[local-name()="Name"] | .//*[local-name()="SpecifiedTradeProduct"]/*[local-name()="Name"]'),
                'quantity' => $lineValue('.//*[local-name()="InvoicedQuantity" or local-name()="CreditedQuantity" or local-name()="BilledQuantity"]'),
                'net' => $this->amount($lineValue('.//*[local-name()="LineExtensionAmount"] | .//*[local-name()="SpecifiedTradeSettlementLineMonetarySummation"]/*[local-name()="LineTotalAmount"]'))];
        }

        return array_filter(['line_items' => $lines, 'supplier_name' => $supplier, 'reference' => $reference, 'issued_on' => $this->date($issued), 'payment_due_on' => $this->date($due),
            'net_eur' => $this->amount($net), 'gross_eur' => $this->amount($gross), 'vat_eur' => $this->amount($vat), 'source_currency' => strtoupper($currency ?? 'EUR'),
            'credit_note' => $credit, 'service_on' => $this->date($service)], fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string,mixed> */
    public function text(string $text): array
    {
        $match = static function (string $pattern) use ($text): ?string {
            return preg_match($pattern, $text, $matches) === 1 ? trim($matches[1]) : null;
        };
        $supplier = $this->supplierName($text);
        $reference = $match('/(?:(?:Rechnungs|Gutschrift(?:s)?)(?:nummer|[- ]?Nr\.?|[- ]?ID)|(?:Invoice|Credit\s+Note)\s*(?:Number|No\.?|ID|#))\s*[:#]?\s*([\p{L}\p{N}][\p{L}\p{N}\/._-]{1,119})/iu');
        $net = $match('/(?:Nettobetrag|Netto(?:summe)?|Subtotal|Total\s+excl\.?\s*(?:tax|VAT))[^\d\r\n]{0,20}([\d.,]+)[ \t]*(?:EUR|USD|€|\$)?/iu');
        $gross = $match('/(?:Bruttobetrag|Gesamtbetrag|Rechnungsbetrag|Erstattungsbetrag|Rückerstattungsbetrag|(?:Rückerstattung|Erstattung)(?:\h+in\h+Höhe\h+von)?|Refund(?:ed)?\s+(?:amount|total)|Invoice\s+Total|Total\s+incl\.?\s*(?:tax|VAT))[^\d\r\n]{0,20}([\d.,]+)[ \t]*(?:EUR|USD|€|\$)?/iu');
        $issued = $match('/(?:Rechnungsdatum|Belegdatum|Invoice\s+Date|Date\s+of\s+issue)\s*:?\s*(\d{4}-\d{2}-\d{2}|\d{1,2}\.\d{1,2}\.\d{4})/iu');
        $due = $match('/(?:Fällig(?:\s+am|keitsdatum)?|Zah[li1]bar\s+bis|Zahlungsziel|Due\s+Date|Payment\s+due)\s*:?\s*(\d{4}-\d{2}-\d{2}|\d{1,2}\.\d{1,2}\.\d{4})/iu');
        $issuedDate = $this->date($issued);
        $dueDate = $this->date($due);
        if ($dueDate === null && $issuedDate !== null) {
            $days = $match('/(?:Zahlungsziel\s*:?\s*|zahlbar\s+(?:innerhalb(?:\s+von)?|binnen)\s+|Payment\s+terms\s*:?\s*(?:net\s+)?|Net\s+)(\d{1,3})\s*(?:Tage(?:n)?|days)\b/iu');
            if ($days !== null && (int) $days <= 365) {
                $dueDate = CarbonImmutable::parse($issuedDate)->addDays((int) $days)->toDateString();
            }
        }
        $currency = preg_match('/\b(USD|GBP|CHF)\b/', $text, $currencies) === 1 ? $currencies[1] : (str_contains($text, '€') || preg_match('/\bEUR\b/', $text) ? 'EUR' : null);

        return array_filter(['supplier_name' => $supplier, 'reference' => $reference, 'net_eur' => $this->amount($net), 'gross_eur' => $this->amount($gross),
            'issued_on' => $issuedDate, 'payment_due_on' => $dueDate, 'source_currency' => $currency,
            'credit_note' => preg_match('/\b(Gutschrift|Rückerstattung|Erstattung|Refund|Credit\s+Note)\b/iu', $text) === 1], fn (mixed $value): bool => $value !== null);
    }

    private function supplierName(string $text): ?string
    {
        if (preg_match('/(?:Rechnungssteller|Leistungserbringer|Lieferant|Invoice\h+from|Supplier)\h*:\h*([^\r\n]{2,255})/iu', $text, $matches) === 1) {
            return trim($matches[1]);
        }
        $header = preg_split('/(?:Rechnung\h+an|Rechnungsempfänger|Bill\h+to|Invoice\h+to|Kunde(?:nanschrift)?)\h*:?/iu', $text, 2)[0];
        $header = implode("\n", array_slice(preg_split('/\R/u', trim($header)), 0, 12));
        foreach ([Supplier::class, ExternalServiceProvider::class] as $model) {
            $known = $model::query()->get(['name'])->sortByDesc(fn ($supplier): int => mb_strlen($supplier->name))
                ->first(fn ($supplier): bool => mb_stripos($header, $supplier->name) !== false);
            if ($known !== null) {
                return $known->name;
            }
        }
        foreach (preg_split('/\R/u', $header) as $line) {
            if (preg_match('/^\h*([\p{L}][\p{L}\p{N} &.,()\/’\x{0027}-]{1,180}\b(?:GmbH(?:\h*&\h*Co\.?\h*KG)?|UG\h*\(haftungsbeschränkt\)|AG|KG|OHG|e\.?K\.?|Ltd\.?|Limited|Inc\.?|LLC))(?=\h*(?:[|·]|$))/iu', $line, $matches) === 1) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    private function amount(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/\s+/u', '', $value);
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $decimal = strrpos($value, ',') > strrpos($value, '.') ? ',' : '.';
            $value = str_replace($decimal === ',' ? '.' : ',', '', $value);
        }
        $value = str_replace(',', '.', $value);

        return preg_match(Eur::INPUT_PATTERN, $value) === 1 ? Eur::decimal(Eur::parse($value)) : null;
    }

    private function date(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        foreach (['!Y-m-d', '!d.m.Y', '!Ymd'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat($format, $value);
                $errors = CarbonImmutable::getLastErrors();
                if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                    return $date->toDateString();
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }
}
