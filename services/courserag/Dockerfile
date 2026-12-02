FROM python:3.12.12-slim-bookworm AS base
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 PIP_NO_CACHE_DIR=1
WORKDIR /app
COPY pyproject.toml /app/
COPY requirements.lock requirements-embeddings.lock /app/
COPY courserag /app/courserag
RUN pip install -r requirements.lock && pip install --no-deps . && useradd --uid 10001 --create-home rag && mkdir /data && chown rag /data
USER rag
CMD ["uvicorn", "courserag.api:app", "--host", "0.0.0.0", "--port", "8000", "--no-access-log", "--limit-concurrency", "40"]

FROM base AS embeddings
USER root
ARG E5_REVISION=d128750597153bb5987e10b1c3493a34e5a4502a
ARG BM25_REVISION=22b8d2af71a76161e18dd432d2cee0eefa66e412
RUN pip install -r requirements-embeddings.lock --extra-index-url https://download.pytorch.org/whl/cpu
RUN python -c "from sentence_transformers import SentenceTransformer; m=SentenceTransformer('intfloat/multilingual-e5-base',revision='${E5_REVISION}',device='cpu'); m.save('/models/e5')"
RUN python -c "from huggingface_hub import snapshot_download; snapshot_download('Qdrant/bm25',revision='${BM25_REVISION}',local_dir='/models/bm25')"
RUN chmod -R a+rX /models
ENV HF_HUB_OFFLINE=1 TRANSFORMERS_OFFLINE=1
USER rag
CMD ["uvicorn", "courserag.embeddings:app", "--host", "0.0.0.0", "--port", "8001", "--no-access-log", "--limit-concurrency", "40"]
