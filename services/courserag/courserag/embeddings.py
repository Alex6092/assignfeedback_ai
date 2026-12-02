"""One model instance for both ingestion and query traffic, CPU only."""
import os
import threading
from contextlib import asynccontextmanager, contextmanager

from fastapi import Depends, FastAPI, HTTPException

from .api import authorize
from .contracts import ChunkRequest, Embed
from .extract import chunks


class PriorityGate:
    def __init__(self):
        self.condition = threading.Condition()
        self.busy, self.waiting_queries = False, 0

    @contextmanager
    def enter(self, query):
        with self.condition:
            self.waiting_queries += int(query)
            while self.busy or (not query and self.waiting_queries):
                self.condition.wait()
            self.waiting_queries -= int(query)
            self.busy = True
        try:
            yield
        finally:
            with self.condition:
                self.busy = False
                self.condition.notify_all()


gate = PriorityGate()
chunk_lock = threading.Lock()


@asynccontextmanager
async def lifespan(app):
    import torch
    from sentence_transformers import SentenceTransformer
    from fastembed import SparseTextEmbedding
    from transformers import AutoTokenizer
    torch.set_num_threads(int(os.environ.get("EMBED_THREADS", "3")))
    # Local directory downloaded at build time from a fixed revision, no runtime model updates.
    app.state.model = SentenceTransformer(os.environ.get("MODEL_PATH", "/models/e5"), device="cpu",
                                         local_files_only=True)
    # Independent tokenizer: chunking does not mutate the inference tokenizer's truncation state.
    app.state.tokenizer = AutoTokenizer.from_pretrained(os.environ.get("MODEL_PATH", "/models/e5"),
                                                       local_files_only=True)
    app.state.bm25 = SparseTextEmbedding("Qdrant/bm25", language="french", specific_model_path="/models/bm25",
                                        local_files_only=True)
    yield


app = FastAPI(lifespan=lifespan, dependencies=[Depends(authorize)], docs_url=None, redoc_url=None)


@app.post("/v1/chunks")
def split(body: ChunkRequest):
    with chunk_lock:
        return {"texts": list(chunks(body.text, app.state.tokenizer, title=body.title))}


@app.post("/v1/embed")
def embed(body: Embed):
    model = app.state.model
    texts = body.texts
    if body.query and len(texts) != 1:
        raise HTTPException(422, "invalid_query")
    prefix = "query: " if body.query else "passage: "
    result = []
    for text in texts:
        with gate.enter(body.query):
            if body.query:
                text = model.tokenizer.decode(model.tokenizer.encode(text, add_special_tokens=False)[:480])
            if len(model.tokenizer.encode(prefix + text)) > 512:
                raise HTTPException(422, "chunk_too_long")
            dense = model.encode([prefix + text], normalize_embeddings=True)[0].tolist()
            sparse = next(app.state.bm25.query_embed(text) if body.query else app.state.bm25.embed([text]))
        result.append({"text": text, "dense": dense,
                       "sparse": {"indices": sparse.indices.tolist(), "values": sparse.values.tolist()}})
    return {"items": result}
