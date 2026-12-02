import hmac
import logging
import os
import time
from contextlib import asynccontextmanager

from fastapi import Depends, FastAPI, Header, HTTPException

from .contracts import Delete, Ingestion, Search
from .runtime import EmbedClient, components, secret
from .store import Conflict


def authorize(authorization: str = Header(default="")):
    if not hmac.compare_digest(authorization, "Bearer " + secret()):
        raise HTTPException(401, "unauthorized")


def create_app(store=None, index=None, embed=None):
    @asynccontextmanager
    async def lifespan(app):
        secret()
        logger = logging.getLogger("courserag")
        logger.setLevel(logging.INFO)
        if not logger.handlers:
            logger.addHandler(logging.StreamHandler())
        if not os.environ.get("RAG_INSTANCE"):
            raise RuntimeError("RAG_INSTANCE is required")
        if app.state.store is None:
            app.state.store, app.state.index = components()
        # Worker creates the collection; readiness remains false until it has done so.
        yield

    app = FastAPI(title="Moodle Course RAG", lifespan=lifespan,
                  dependencies=[Depends(authorize)], docs_url=None, redoc_url=None)
    app.state.store, app.state.index, app.state.embed = store, index, embed or EmbedClient()

    def scoped(instance):
        if instance != os.environ.get("RAG_INSTANCE"):
            raise HTTPException(403, "wrong_instance")

    @app.exception_handler(Conflict)
    async def conflict_handler(request, exc):
        from fastapi.responses import JSONResponse
        return JSONResponse(status_code=409, content={"detail": str(exc)})

    @app.get("/health/ready")
    def ready():
        try:
            app.state.index.client.get_collection(app.state.index.collection)
            app.state.embed(["ready"], query=True)
        except Exception:
            raise HTTPException(503, "not_ready") from None
        return {"ready": True, "collection": app.state.index.collection}

    @app.post("/v1/ingestions", status_code=202)
    def ingest(body: Ingestion):
        scoped(body.instance)
        return {"id": app.state.store.enqueue(body)}

    @app.get("/v1/ingestions/{job_id}")
    def status(job_id: int):
        job = app.state.store.get_job(job_id, os.environ["RAG_INSTANCE"])
        if not job:
            raise HTTPException(404, "not_found")
        return job

    @app.delete("/v1/sources/{source_id}", status_code=202)
    def delete(source_id: int, body: Delete):
        scoped(body.instance)
        if source_id <= 0:
            raise HTTPException(422, "invalid_source")
        return {"id": app.state.store.enqueue({**body.model_dump(), "source_id": source_id}, deleted=True)}

    @app.post("/v1/search")
    def search(body: Search):
        scoped(body.instance)
        start = time.monotonic()
        permitted = app.state.store.permitted(body)
        if not permitted:
            return {"status": "empty", "hits": []}
        try:
            vector = app.state.embed([body.query], query=True)[0]
            hits = app.state.index.search(body, permitted, vector,
                                         float(os.environ.get("MIN_DENSE_SCORE", "0.78")))
            # A deletion/new revision can arrive while the search is running.
            live = {(r.source_id, r.revision, r.content_hash) for r in app.state.store.permitted(body)}
            hits = [h for h in hits if (h["source_id"], h["revision"], h["content_hash"]) in live]
        except Exception:
            raise HTTPException(503, "search_unavailable") from None
        logging.getLogger("courserag").info("search course=%s hits=%s duration_ms=%s", body.course_id,
                                           len(hits), round((time.monotonic() - start) * 1000))
        return {"status": "ok" if hits else "empty", "hits": hits}

    return app


app = create_app()
