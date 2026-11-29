import base64
import hmac
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time
from email import policy
from email.parser import BytesParser
from html.parser import HTMLParser
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import BoundedSemaphore
import xml.etree.ElementTree as ET

SLOTS = BoundedSemaphore(1)
MAX_BYTES = 10 * 1024 * 1024
MAX_PAGES = 20
MAX_ATTACHMENTS = 20
MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024
MAX_EMAIL_BYTES = 50 * 1024 * 1024


class MessageText(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.parts = []
        self.hidden = 0

    def handle_starttag(self, tag, attrs):
        if tag in {"script", "style", "head", "template"}:
            self.hidden += 1
        if not self.hidden and tag in {"br", "p", "div", "tr", "li", "h1", "h2", "h3"}:
            self.parts.append("\n")

    def handle_endtag(self, tag):
        if not self.hidden and tag in {"td", "th"}:
            self.parts.append(" ")
        if tag in {"script", "style", "head", "template"}:
            self.hidden = max(0, self.hidden - 1)
        if not self.hidden and tag in {"p", "div", "tr", "li"}:
            self.parts.append("\n")

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)


def email_text(content):
    if not content or len(content) > MAX_EMAIL_BYTES:
        raise ValueError("Unsupported message size")
    message = BytesParser(policy=policy.default).parsebytes(content)
    if not any(message.get(header) for header in ("From", "Subject", "Date")):
        raise ValueError("Missing message headers")
    parts_seen = 0

    def body(part, depth=0):
        nonlocal parts_seen
        parts_seen += 1
        if depth > 8 or parts_seen > 200:
            raise ValueError("Message nesting exceeds limit")
        if part.get_content_type() == "message/rfc822":
            return "\n\n".join(body(child, depth + 1) for child in part.get_payload())
        if part.get_content_disposition() == "attachment":
            return ""
        if part.is_multipart():
            children = list(part.iter_parts())
            if part.get_content_subtype() == "alternative":
                children.sort(key=lambda child: child.get_content_type() != "text/plain")
                for child in children:
                    text = body(child, depth + 1)
                    if text.strip():
                        return text
                return ""
            return "\n\n".join(body(child, depth + 1) for child in children)
        if part.get_content_type() not in {"text/plain", "text/html"}:
            return ""
        try:
            text = part.get_content()
        except (LookupError, UnicodeError):
            text = (part.get_payload(decode=True) or b"").decode("utf-8", errors="replace")
        if part.get_content_type() == "text/html":
            parser = MessageText()
            parser.feed(text)
            text = "".join(parser.parts)
        return text[:150000]

    text = body(message)
    text = re.sub(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]", "", text)
    text = re.sub(r"\n[ \t]*\n(?:[ \t]*\n)+", "\n\n", text).strip()
    return {"text": text[:150000]}


class InvoiceTreeBuilder(ET.TreeBuilder):
    def doctype(self, name, public_id, system_id):
        raise ValueError("Document types are not supported")


def is_invoice_xml(content):
    try:
        root = ET.fromstring(content, parser=ET.XMLParser(target=InvoiceTreeBuilder()))
    except (ET.ParseError, ValueError, LookupError):
        return False
    paths = {
        "{urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100}CrossIndustryInvoice":
            "{urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100}ExchangedDocument/"
            "{urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100}ID",
        "{urn:oasis:names:specification:ubl:schema:xsd:Invoice-2}Invoice":
            "{urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2}ID",
        "{urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2}CreditNote":
            "{urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2}ID",
    }
    path = paths.get(root.tag)
    return path is not None and bool((root.findtext(path) or "").strip())


def embedded_files(source, root, execute):
    try:
        listing = execute(["pdfdetach", "-list", str(source)], 10)
    except (subprocess.SubprocessError, OSError):
        raise ValueError("Embedded files cannot be listed")
    attachments = re.findall(r"^(\d+):\s*(.+)$", listing, re.MULTILINE)
    if len(attachments) > MAX_ATTACHMENTS:
        raise ValueError("Too many embedded attachments")
    files, warnings, total = [], [], 0
    for number, name in attachments:
        try:
            target = root / f"embedded-{number}"
            execute(["pdfdetach", "-save", number, "-o", str(target), str(source)], 10)
            if target.stat().st_size > MAX_BYTES:
                warnings.append("An embedded attachment exceeds 10 MB and was not included.")
                continue
            total += target.stat().st_size
            if total > MAX_ATTACHMENT_BYTES:
                warnings.append("The embedded attachments exceed 20 MB in total. Further files were not included.")
                break
            content = target.read_bytes()
        except (subprocess.SubprocessError, OSError):
            warnings.append("An embedded attachment could not be read. Please check the original.")
            continue
        files.append({"filename": name.strip(), "content": base64.b64encode(content).decode("ascii")})
    return files, warnings


def embedded_invoice(files):
    invoice = None
    for attachment in files:
        if not attachment["filename"].lower().endswith(".xml"):
            continue
        content = base64.b64decode(attachment["content"])
        if is_invoice_xml(content):
            if invoice is not None and invoice != content:
                raise ValueError("Multiple different invoice XML attachments")
            invoice = content
    return invoice


def run(arguments, timeout=25):
    result = subprocess.run(arguments, capture_output=True, timeout=timeout, check=True, env={**os.environ, "OMP_THREAD_LIMIT": "2", "LC_ALL": "C.UTF-8"})
    return result.stdout.decode("utf-8", errors="replace")


def extract(content, mime, attachments_only=False):
    deadline = time.monotonic() + 60

    def execute(arguments, timeout=25):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise subprocess.TimeoutExpired(arguments, 60)
        return run(arguments, min(timeout, remaining))

    with tempfile.TemporaryDirectory(prefix="invoice-") as directory:
        root = Path(directory)
        source = root / ("source.pdf" if mime == "application/pdf" else "source.image")
        source.write_bytes(content)
        attachments, warnings = [], []
        if mime == "application/pdf":
            attachments, warnings = embedded_files(source, root, execute)
            if attachments_only:
                return {"attachments": attachments, "attachment_warnings": warnings}
            embedded = embedded_invoice(attachments)
            if embedded is not None:
                return {"text": "", "method": "embedded-xml", "embedded_xml": base64.b64encode(embedded).decode("ascii"),
                        "attachments": attachments, "attachment_warnings": warnings}
            info = execute(["pdfinfo", str(source)], 10)
            pages = re.search(r"^Pages:\s*(\d+)", info, re.MULTILINE)
            if pages is None or int(pages.group(1)) > MAX_PAGES:
                raise ValueError("Unsupported page count")
            text = execute(["pdftotext", "-layout", "-f", "1", "-l", str(MAX_PAGES), str(source), "-"], 20)
            if len(text.strip()) >= 60:
                return {"text": text[:150000], "method": "pdf-text", "embedded_xml": None,
                        "attachments": attachments, "attachment_warnings": warnings}
            execute(["pdftoppm", "-r", "120", "-png", "-f", "1", "-l", str(MAX_PAGES), str(source), str(root / "page")], 25)
            images = sorted(root.glob("page-*.png"))
        else:
            images = [source]
        if not images:
            raise ValueError("No images")
        text = "\n\n".join(execute(["tesseract", str(image), "stdout", "-l", "deu+eng", "--psm", "3"], 20) for image in images)
        return {"text": text[:150000], "method": "local-ocr", "embedded_xml": None,
                "attachments": attachments, "attachment_warnings": warnings}


def extract_attachments(content):
    return extract(content, "application/pdf", attachments_only=True)


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def reply(self, status, payload):
        data = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        self.reply(200 if self.path == "/health" else 404, {"status": "local", "engine": "tesseract+poppler"})

    def do_POST(self):
        token = os.environ.get("INVOICE_OCR_TOKEN", "")
        if not token or not hmac.compare_digest(self.headers.get("Authorization", ""), "Bearer " + token):
            return self.reply(401, {"error": "Unauthorized"})
        if self.path not in {"/extract", "/attachments", "/email"}:
            return self.reply(404, {"error": "Not found"})
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            length = 0
        mime = self.headers.get("Content-Type", "").split(";")[0]
        maximum = MAX_EMAIL_BYTES if self.path == "/email" else MAX_BYTES
        allowed = {"message/rfc822"} if self.path == "/email" else {"application/pdf", "image/png", "image/jpeg"}
        if length <= 0 or length > maximum or mime not in allowed:
            return self.reply(413, {"error": "Unsupported input"})
        if not SLOTS.acquire(blocking=False):
            return self.reply(429, {"error": "Busy"})
        try:
            self.connection.settimeout(30)
            content = self.rfile.read(length)
            if len(content) != length:
                raise ValueError("Truncated body")
            if self.path == "/attachments" and mime != "application/pdf":
                raise ValueError("Only PDFs have embedded attachments")
            if self.path == "/email":
                result = email_text(content)
            else:
                result = extract_attachments(content) if self.path == "/attachments" else extract(content, mime)
            self.reply(200, result)
        except (ValueError, RecursionError, subprocess.SubprocessError, OSError):
            self.reply(422, {"error": "Document cannot be processed locally"})
        finally:
            SLOTS.release()


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
