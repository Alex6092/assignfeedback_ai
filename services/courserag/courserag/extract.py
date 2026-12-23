"""Bounded text-only extraction. No remote fetching, macros, OCR or archive execution."""
import base64
import io
import re
import zipfile

from bs4 import BeautifulSoup
from docx import Document
from pypdf import PdfReader


def html_blocks(html):
    soup = BeautifulSoup(html, "html.parser")
    for tag in soup.select("script, style, iframe, object, embed, form, [hidden], [aria-hidden=true]"):
        tag.decompose()
    for table in soup.find_all("table"):
        rows = [[c.get_text(" ", strip=True) for c in tr.find_all(["th", "td"], recursive=False)]
                for tr in table.find_all("tr")]
        rows = [r for r in rows if r]
        header = " | ".join(rows[0]) if rows else ""
        # Repeat headers on each row, so chunk boundaries cannot detach them.
        table.replace_with("\n\n" + "\n\n".join(header + "\n" + " | ".join(r) for r in rows[1:])
                           + (header if len(rows) == 1 else "") + "\n\n")
    for pre in soup.find_all("pre"):
        pre.replace_with("\n\n```\n" + pre.get_text() + "\n```\n\n")
    for tag in soup.find_all(re.compile(r"^h[1-6]$")):
        tag.replace_with("\n\n" + "#" * int(tag.name[1]) + " " + tag.get_text(" ", strip=True) + "\n\n")
    for tag in soup.find_all(["p", "div", "li", "br"]):
        tag.insert_before("\n\n")
        tag.insert_after("\n\n")
    return soup.get_text()


def decode(raw):
    """UTF-8, sinon les encodages du Bloc-notes et des anciens fichiers Windows."""
    if raw[:2] in (b"\xff\xfe", b"\xfe\xff"):
        text = raw.decode("utf-16")
    else:
        try:
            text = raw.decode("utf-8-sig")
        except UnicodeDecodeError:
            text = raw.decode("cp1252", "replace")
    if "\x00" in text:
        raise ValueError("unreadable_file")  # Fichier binaire renommé en .txt.
    return text


def extract(data):
    raw = base64.b64decode(data["content"], validate=True)
    if len(raw) > 20_000_000:
        raise ValueError("file_too_large")
    kind = data["format"]
    if kind == "pdf":
        pdf = PdfReader(io.BytesIO(raw))
        if pdf.is_encrypted or len(pdf.pages) > 500:
            raise ValueError("unsupported_pdf")
        blocks = [(f"Page {i + 1}", page.extract_text() or "") for i, page in enumerate(pdf.pages)]
        if not any(len(text.strip()) >= 30 for _, text in blocks):
            raise ValueError("pdf_needs_ocr")
    elif kind == "docx":
        with zipfile.ZipFile(io.BytesIO(raw)) as z:
            if sum(i.file_size for i in z.infolist()) > 50_000_000:
                raise ValueError("expanded_file_too_large")
        doc = Document(io.BytesIO(raw))
        text = []
        for block in doc.iter_inner_content():
            if hasattr(block, "text"):
                text.append(block.text)
            else:
                rows = [[cell.text for cell in r.cells] for r in block.rows]
                if rows:
                    text.extend(" | ".join(rows[0]) + "\n" + " | ".join(row) for row in rows[1:] or rows)
        blocks = [("", "\n\n".join(text))]
    else:
        text = decode(raw)
        blocks = [("", html_blocks(text) if kind == "html" else text)]
    if sum(len(text) for _, text in blocks) > 2_000_000:
        raise ValueError("extracted_text_too_large")
    if not any(text.strip() for _, text in blocks):
        raise ValueError("empty_text")
    return blocks


def chunks(text, tokenizer, title="", max_tokens=440, overlap=50):
    """Token-bounded chunks. Keep blocks intact; explicitly mark oversized block windows."""
    def bounded_heading(value):
        return tokenizer.decode(tokenizer.encode(value, add_special_tokens=False)[:96])
    heading = bounded_heading(title)
    current = ""

    def count(value):
        return len(tokenizer.encode(value, add_special_tokens=False))

    def emit(value, suffix=""):
        return (heading + "\n" + suffix + value).strip()

    # Fenced code is atomic even when it contains blank lines or Markdown-looking comments.
    blocks = []
    for i, part in enumerate(re.split(r"(```[^\n]*\n.*?\n```)", text, flags=re.S)):
        blocks.extend([part] if i % 2 else re.split(r"\n\s*\n", part))
    for block in blocks:
        block = block.strip()
        if not block:
            continue
        if re.match(r"^#{1,6} ", block):
            if current:
                yield emit(current)
                current = ""
            heading = bounded_heading((title + " / " if title else "") + block.lstrip("# "))
            continue
        if count("passage: " + emit(current + "\n\n" + block)) <= max_tokens:
            current = (current + "\n\n" + block).strip()
            continue
        previous = current
        if current:
            yield emit(current)
            current = ""
        if count("passage: " + emit(block)) <= max_tokens:
            # Overlap only if it fits without cutting this new semantic block.
            tail = tokenizer.decode(tokenizer.encode(previous, add_special_tokens=False)[-overlap:]) if previous else ""
            candidate = (tail + "\n\n" + block).strip()
            current = candidate if count("passage: " + emit(candidate)) <= max_tokens else block
            continue
        marker = "[Extrait d'un bloc long ; suite dans la source]\n"
        if count("passage: " + emit("x", marker)) >= max_tokens:
            raise ValueError("heading_too_long")
        start = 0
        while start < len(block):
            # Slice the ORIGINAL text, not tokenizer.decode(), which can destroy code indentation.
            low, high = 1, min(4096, len(block) - start)
            while low < high:
                middle = (low + high + 1) // 2
                if count("passage: " + emit(block[start:start + middle], marker)) <= max_tokens:
                    low = middle
                else:
                    high = middle - 1
            end = start + low
            if end < len(block):
                newline = block.rfind('\n', start + low // 2, end)
                if newline >= 0:
                    end = newline + 1
            part = block[start:end]
            yield emit(part, marker)
            if end >= len(block):
                break
            # Repeat complete trailing lines only when they fit the overlap budget.
            tail = ''
            for line in reversed(part.splitlines(keepends=True)):
                if count(line + tail) > overlap or len(line + tail) >= len(part):
                    break
                tail = line + tail
            start = end - len(tail)
    if current:
        yield emit(current)
