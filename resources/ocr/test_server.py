import base64
import subprocess
import unittest
from unittest.mock import patch

import server


CII = b'''<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"
 xmlns:ram="urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100">
 <rsm:ExchangedDocument><ram:ID>XML-2026-100</ram:ID></rsm:ExchangedDocument>
</rsm:CrossIndustryInvoice>'''
UBL = b'''<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"
 xmlns:c="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
 <c:ID>UBL-2026-100</c:ID></Invoice>'''
PDF_TEXT = "Invoice with ordinary readable PDF text, no usable structured invoice attachment."


def pdf(attachments=(), text=PDF_TEXT):
    def literal(value):
        return b"(" + value.replace(b"\\", b"\\\\").replace(b"(", b"\\(").replace(b")", b"\\)") + b")"

    names = b" ".join(literal(name.encode()) + f" {6 + index * 2} 0 R".encode()
                      for index, (name, _) in enumerate(attachments))
    content = b"BT /F1 12 Tf 30 800 Td " + literal(text.encode()) + b" Tj ET"
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R /Names << /EmbeddedFiles << /Names [" + names + b"] >> >> >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        f"<< /Length {len(content)} >>\nstream\n".encode() + content + b"\nendstream",
    ]
    for index, (name, data) in enumerate(attachments):
        objects.extend([
            b"<< /Type /Filespec /F " + literal(name.encode()) + f" /EF << /F {7 + index * 2} 0 R >> >>".encode(),
            f"<< /Type /EmbeddedFile /Length {len(data)} >>\nstream\n".encode() + data + b"\nendstream",
        ])
    output = b"%PDF-1.4\n"
    offsets = [0]
    for index, obj in enumerate(objects, 1):
        offsets.append(len(output))
        output += f"{index} 0 obj\n".encode() + obj + b"\nendobj\n"
    start = len(output)
    output += f"xref\n0 {len(offsets)}\n0000000000 65535 f \n".encode()
    output += b"".join(f"{offset:010} 00000 n \n".encode() for offset in offsets[1:])
    return output + f"trailer\n<< /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{start}\n%%EOF\n".encode()


class EmbeddedInvoiceTest(unittest.TestCase):
    def test_embedded_pdf_and_other_files_are_returned_with_their_exact_bytes(self):
        embedded_pdf = pdf(text="Attached evidence")
        files = [("evidence.pdf", embedded_pdf), ("metadata.xml", b"<metadata/>"), ("../notes.txt", b"Notes")]

        result = server.extract(pdf(files), "application/pdf")

        self.assertEqual("pdf-text", result["method"])
        self.assertEqual(dict(files), {item["filename"]: base64.b64decode(item["content"]) for item in result["attachments"]})
        self.assertEqual([], result["attachment_warnings"])

    def test_backfill_reads_attachments_without_running_text_extraction_or_ocr(self):
        original_run = server.run

        def attachments_only(arguments, timeout=25):
            self.assertEqual("pdfdetach", arguments[0])
            return original_run(arguments, timeout)

        with patch.object(server, "run", side_effect=attachments_only):
            result = server.extract_attachments(pdf([("evidence.pdf", pdf())]))

        self.assertEqual("evidence.pdf", result["attachments"][0]["filename"])

    def test_combined_size_limit_and_failed_extraction_are_visible_in_warnings(self):
        with patch.object(server, "MAX_ATTACHMENT_BYTES", 5):
            result = server.extract_attachments(pdf([("one.txt", b"123"), ("two.txt", b"456")]))
        self.assertEqual(1, len(result["attachments"]))
        self.assertEqual(1, len(result["attachment_warnings"]))

        original_run = server.run

        def failed_first(arguments, timeout=25):
            if arguments[0:3] == ["pdfdetach", "-save", "1"]:
                raise subprocess.CalledProcessError(1, arguments)
            return original_run(arguments, timeout)

        with patch.object(server, "run", side_effect=failed_first):
            result = server.extract_attachments(pdf([("one.txt", b"123"), ("two.txt", b"456")]))
        self.assertEqual(["two.txt"], [item["filename"] for item in result["attachments"]])
        self.assertEqual(1, len(result["attachment_warnings"]))

    def test_invoice_xml_is_returned_without_pdf_text_rasterization_or_ocr(self):
        original_run = server.run

        def attachments_only(arguments, timeout=25):
            self.assertEqual("pdfdetach", arguments[0])
            return original_run(arguments, timeout)

        for name, xml in [("factur-x.xml", CII), ("XRECHNUNG.XML", UBL)]:
            with self.subTest(name=name), patch.object(server, "run", side_effect=attachments_only):
                result = server.extract(pdf([(name, xml)]), "application/pdf")
                self.assertEqual("embedded-xml", result["method"])
                self.assertEqual("", result["text"])
                self.assertEqual(xml, base64.b64decode(result["embedded_xml"]))

    def test_unrelated_or_invalid_xml_does_not_hide_a_later_invoice(self):
        invalid = {
            "metadata": b"<metadata><title>Invoice</title></metadata>",
            "wrong namespace": b"<Invoice xmlns='urn:other'><ID>WRONG</ID></Invoice>",
            "missing invoice id": CII.replace(b"<ram:ID>XML-2026-100</ram:ID>", b""),
            "malformed": b"<broken",
            "unknown encoding": b"<?xml version='1.0' encoding='not-an-encoding'?>" + UBL,
            "doctype": b"<!DOCTYPE Invoice [<!ENTITY x 'secret'>]>" + UBL,
            "utf16 doctype": ("<!DOCTYPE Invoice [<!ENTITY x 'secret'>]>" + UBL.decode()).encode("utf-16"),
        }
        for name, xml in invalid.items():
            with self.subTest(name=name):
                result = server.extract(pdf([("first.xml", xml), ("invoice.xml", CII)]), "application/pdf")
                self.assertEqual("embedded-xml", result["method"])
                self.assertEqual(CII, base64.b64decode(result["embedded_xml"]))

    def test_pdf_text_is_used_when_no_usable_invoice_xml_exists(self):
        for attachments in [[], [("metadata.xml", b"<metadata/>")], [("factur-x.xml", b"<broken")]]:
            with self.subTest(attachments=attachments):
                result = server.extract(pdf(attachments), "application/pdf")
                self.assertEqual("pdf-text", result["method"])
                self.assertIsNone(result["embedded_xml"])
                self.assertIn(PDF_TEXT, result["text"])

    def test_scans_still_use_ocr_when_the_only_xml_attachment_is_unrelated(self):
        original_run = server.run

        def ocr_result(arguments, timeout=25):
            return "Scanned invoice" if arguments[0] == "tesseract" else original_run(arguments, timeout)

        with patch.object(server, "run", side_effect=ocr_result) as commands:
            result = server.extract(pdf([("metadata.xml", b"<metadata/>")], text=""), "application/pdf")

        self.assertEqual("local-ocr", result["method"])
        self.assertEqual("Scanned invoice", result["text"])
        self.assertIsNone(result["embedded_xml"])
        self.assertIn("tesseract", [call.args[0][0] for call in commands.call_args_list])

    def test_a_failed_attachment_does_not_prevent_reading_a_later_invoice(self):
        original_run = server.run

        def failed_first(arguments, timeout=25):
            if arguments[0:3] == ["pdfdetach", "-save", "1"]:
                raise subprocess.CalledProcessError(1, arguments)
            return original_run(arguments, timeout)

        with patch.object(server, "run", side_effect=failed_first):
            result = server.extract(pdf([("bad.xml", b"<metadata/>"), ("factur-x.xml", CII)]), "application/pdf")

        self.assertEqual(CII, base64.b64decode(result["embedded_xml"]))

    def test_different_embedded_invoices_are_rejected_as_ambiguous(self):
        with self.assertRaises(ValueError):
            server.extract(pdf([("one.xml", CII), ("two.xml", CII.replace(b"XML-2026-100", b"XML-2026-200"))]), "application/pdf")

    def test_oversized_xml_and_too_many_xml_attachments_are_bounded(self):
        with patch.object(server, "MAX_BYTES", len(CII) - 1):
            result = server.extract(pdf([("factur-x.xml", CII)]), "application/pdf")
        self.assertEqual("pdf-text", result["method"])
        self.assertIsNone(result["embedded_xml"])
        with self.assertRaises(ValueError):
            server.extract(pdf([(f"{number}.xml", b"<metadata/>") for number in range(21)]), "application/pdf")


class EmailTests(unittest.TestCase):
    def test_plain_message_decodes_charset_and_transfer_encoding(self):
        raw = b"From: shop@example.test\r\nSubject: Refund\r\nContent-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nR=FCckerstattung: 19,99 EUR"
        self.assertEqual("Rückerstattung: 19,99 EUR", server.email_text(raw)["text"])

    def test_alternative_body_is_not_duplicated_and_file_contents_are_excluded(self):
        from email.message import EmailMessage
        message = EmailMessage()
        message["Subject"] = "Credit note"
        message.set_content("Refund amount: 19.99 EUR")
        message.add_alternative("<p>Duplicate HTML</p>", subtype="html")
        message.add_attachment(b"Ignore attached text", maintype="text", subtype="plain", filename="notes.txt")
        self.assertEqual("Refund amount: 19.99 EUR", server.email_text(message.as_bytes())["text"])

    def test_html_only_is_converted_to_inert_text_without_tracking_content(self):
        raw = b"Subject: Credit\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<head><style>hidden-style</style></head><script>hidden-script</script><p>Refund &amp; credit</p><table><tr><td>Amount</td><td>19.99 EUR</td></tr></table><img src='https://tracker.invalid/pixel'>"
        text = server.email_text(raw)["text"]
        self.assertIn("Refund & credit", text)
        self.assertIn("Amount 19.99 EUR", text)
        for hidden in ("hidden-style", "hidden-script", "tracker.invalid", "<img"):
            self.assertNotIn(hidden, text)

    def test_forwarded_message_attachment_is_read_without_pdf_payload(self):
        from email.message import EmailMessage
        inner = EmailMessage()
        inner["From"] = "shop@example.test"
        inner["Subject"] = "Refund"
        inner.set_content("Erstattungsbetrag: 42,50 EUR")
        outer = EmailMessage()
        outer["Subject"] = "Fwd: Refund"
        outer.set_content("Bitte prüfen")
        outer.add_attachment(inner)
        outer.add_attachment(b"PRIVATE PDF BYTES", maintype="application", subtype="pdf", filename="file.pdf")
        text = server.email_text(outer.as_bytes())["text"]
        self.assertIn("Bitte prüfen", text)
        self.assertIn("Erstattungsbetrag: 42,50 EUR", text)
        self.assertNotIn("PRIVATE PDF BYTES", text)

    def test_invalid_oversized_or_deeply_nested_messages_fail_explicitly(self):
        with self.assertRaises(ValueError):
            server.email_text(b"Not an email")
        with patch.object(server, "MAX_EMAIL_BYTES", 10), self.assertRaises(ValueError):
            server.email_text(b"Subject: Refund\r\n\r\nBody")
        from email.message import EmailMessage
        message = EmailMessage()
        message["Subject"] = "Refund"
        message.set_content("Amount: 42 EUR")
        for _ in range(10):
            wrapper = EmailMessage()
            wrapper["Subject"] = "Forward"
            wrapper.set_content("Forwarded")
            wrapper.add_attachment(message)
            message = wrapper
        with self.assertRaises(ValueError):
            server.email_text(message.as_bytes())


if __name__ == "__main__":
    unittest.main()
