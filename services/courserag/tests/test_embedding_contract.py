import json
from types import SimpleNamespace

import httpx
import numpy as np
from fastapi.testclient import TestClient

from courserag import embeddings, runtime


class Tokenizer:
    def encode(self, text, **kwargs):
        return text.split()
    def decode(self, tokens):
        return ' '.join(tokens)


class Model:
    tokenizer = Tokenizer()
    def __init__(self):
        self.inputs = []
    def encode(self, texts, **kwargs):
        self.inputs.extend(texts)
        return np.array([[1., 0., 0.]])


class Sparse:
    def embed(self, texts):
        yield SimpleNamespace(indices=np.array([1]), values=np.array([1.]))
    def query_embed(self, text):
        return self.embed([text])


def test_embedding_endpoints_preserve_prefixes_and_reject_oversized_passages(monkeypatch):
    monkeypatch.setenv('RAG_TOKEN', 't' * 32)
    model = Model()
    embeddings.app.state.model = model
    embeddings.app.state.bm25 = Sparse()
    embeddings.app.state.tokenizer = Tokenizer()
    # No lifespan: these are contract doubles, not a claim of real E5 inference.
    client = TestClient(embeddings.app, headers={'Authorization': 'Bearer ' + 't' * 32})
    assert client.post('/v1/embed', json={'texts': ['réseau'], 'query': True}).status_code == 200
    assert client.post('/v1/embed', json={'texts': ['cours'], 'query': False}).status_code == 200
    assert model.inputs == ['query: réseau', 'passage: cours']
    assert client.post('/v1/embed', json={'texts': ['mot ' * 600]}).status_code == 422
    assert client.post('/v1/embed', json={'texts': ['a', 'b'], 'query': True}).status_code == 422
    result = client.post('/v1/chunks', json={'text': 'mot ' * 1500, 'title': 'Titre'}).json()
    assert len(result['texts']) > 3
    assert all(len(text.split()) < 512 for text in result['texts'])
    client.close()


def test_long_documents_are_split_once_then_embedded_in_small_requests(monkeypatch):
    monkeypatch.setenv('RAG_TOKEN', 't' * 32)
    document = 'DOCUMENT\n' * 25000
    received = []
    def handle(request):
        data = json.loads(request.content)
        received.append((request.url.path, data))
        if request.url.path == '/v1/chunks':
            assert data['text'] == document  # No arbitrary character slicing through code blocks.
            assert data['title'] == 'Source'
            return httpx.Response(200, json={'texts': ['chunk ' + str(i) for i in range(17)]})
        assert len(data['texts']) <= 8
        return httpx.Response(200, json={'items': [{'text': t} for t in data['texts']]})
    actual_client = httpx.Client
    monkeypatch.setattr(runtime.httpx, 'Client', lambda **kwargs: actual_client(
        transport=httpx.MockTransport(handle), **kwargs))
    result = runtime.EmbedClient()([document], chunk=True, title='Source')
    assert len(result) == 17
    assert [len(body['texts']) for path, body in received if path == '/v1/embed'] == [8, 8, 1]
