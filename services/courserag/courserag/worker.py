import json
import logging
import time

import httpx
from qdrant_client.http.exceptions import ResponseHandlingException

from .extract import extract
from .runtime import EmbedClient, components

# Le document lui-même est en cause : Moodle ne le renvoie pas tant qu'il n'a pas changé.
DOCUMENT_ERRORS = {"file_too_large", "unsupported_pdf", "pdf_needs_ocr", "expanded_file_too_large",
                   "extracted_text_too_large", "empty_text", "heading_too_long", "unreadable_file"}


def read(data):
    """Une erreur d'analyse vient du fichier : la refaire donnerait la même."""
    try:
        return extract(data)
    except Exception as exc:
        raise ValueError(str(exc) if str(exc) in DOCUMENT_ERRORS else "unreadable_file") from None


def process(store, index, embed, job):
    if not store.current(job):
        store.finish(job, lambda: None)
        return
    data = json.loads(job["payload"])
    try:
        if data.get("deleted"):
            store.finish(job, lambda: index.delete(data))
            return
        passages = []
        for location, text in read(data):
            # The tokenizer first splits the entire block; HTTP embedding batches stay small.
            for item in embed([text], chunk=True, title=data["title"]):
                item["location"] = location
                passages.append(item)
        if not passages:
            raise ValueError("empty_text")
        store.finish(job, lambda: index.replace(data, passages))
    except Exception as exc:
        # Error codes only: parser/HTTP exceptions can contain document text or credentials.
        if isinstance(exc, ValueError) and str(exc) in DOCUMENT_ERRORS:
            safe = str(exc)
        elif isinstance(exc, (httpx.ConnectError, ResponseHandlingException)):
            safe = "service_unavailable"  # Modèle ou index arrêté : le document n'y est pour rien.
        else:
            safe = "processing_failed"
        store.finish(job, lambda: None, safe)
        logging.getLogger("courserag").warning("ingestion id=%s error=%s", job["id"], safe)


def main():
    logging.basicConfig(level=logging.INFO)
    store, index = components()
    index.initialize()
    store.recover()
    embed = EmbedClient()
    while True:
        job = store.claim()
        if job:
            process(store, index, embed, job)
        else:
            time.sleep(1)


if __name__ == "__main__":
    main()
