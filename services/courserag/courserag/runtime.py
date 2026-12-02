import os

import httpx
from qdrant_client import QdrantClient

from .index import Index
from .store import Store


def secret():
    value = os.environ.get("RAG_TOKEN", "")
    if len(value) < 32 or value.startswith("replace_"):
        raise RuntimeError("RAG_TOKEN must contain at least 32 characters")
    return value


def components():
    store = Store(os.environ.get("RAG_DB", "/data/rag.sqlite"))
    index = Index(QdrantClient(url=os.environ.get("QDRANT_URL", "http://qdrant:6333"), timeout=5),
                  os.environ.get("RAG_COLLECTION", "courserag_e5_v1"))
    return store, index


class EmbedClient:
    def __call__(self, texts, query=False, chunk=False, title=""):
        with httpx.Client(timeout=5 if query else 120) as client:
            url = os.environ.get("EMBED_URL", "http://embeddings:8001")
            headers = {"Authorization": "Bearer " + secret()}
            if chunk:
                passages = []
                for text in texts:
                    response = client.post(url + "/v1/chunks", headers=headers,
                                           json={"text": text, "title": title})
                    response.raise_for_status()
                    passages.extend(response.json()["texts"])
                texts = passages
            output = []
            for start in range(0, len(texts), 8):
                response = client.post(url + "/v1/embed", headers=headers,
                                       json={"texts": texts[start:start + 8], "query": query})
                response.raise_for_status()
                output.extend(response.json()["items"])
            return output
