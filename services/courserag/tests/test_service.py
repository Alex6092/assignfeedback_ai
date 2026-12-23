import base64
import io
import json

import pytest
from docx import Document
from fastapi.testclient import TestClient
from pypdf import PdfWriter
from qdrant_client import QdrantClient

from courserag.api import create_app
from courserag.contracts import Ingestion, Search
from courserag.extract import chunks, extract, html_blocks
from courserag.index import Index
from courserag.store import Conflict, Store
from courserag.worker import process

INSTANCE = "moodle_test_instance"
TOKEN = "testing-only-" + "x" * 32


def source(source_id=1, revision=1, text="Le broker distribue les messages MQTT.", course=67, kind="txt"):
    return Ingestion(instance=INSTANCE, course_id=course, source_id=source_id, revision=revision,
                     content_hash=str(revision % 10) * 64, title="MQTT", section="Réseaux", format=kind,
                     content=base64.b64encode(text.encode()).decode())


def fake_embed(texts, query=False, chunk=False, title=""):
    return [{"text": text, "dense": [1., 0., 0.], "sparse": {"indices": [1, 2], "values": [1., 1.]}}
            for text in texts]


@pytest.fixture
def system(tmp_path, monkeypatch):
    monkeypatch.setenv("RAG_TOKEN", TOKEN)
    monkeypatch.setenv("RAG_INSTANCE", INSTANCE)
    store = Store(tmp_path / "jobs.sqlite")
    index = Index(QdrantClient(":memory:"), dimension=3)
    index.initialize()
    with TestClient(create_app(store, index, fake_embed)) as client:
        client.headers["Authorization"] = "Bearer " + TOKEN
        yield store, index, client


def publish(store, index, data):
    job_id = store.enqueue(data)
    job = store.claim()
    process(store, index, fake_embed, job)
    return job_id


def query(data, **changes):
    payload = dict(instance=INSTANCE, course_id=data.course_id, query="broker MQTT",
                   allowed=[dict(source_id=data.source_id, revision=data.revision, content_hash=data.content_hash)])
    payload.update(changes)
    return payload


def test_auth_and_empty_allowlist_never_search(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    assert client.post("/v1/search", json=query(data), headers={"Authorization": "Bearer wrong"}).status_code == 401
    assert client.post("/v1/search", json=query(data, allowed=[])).json()["hits"] == []
    assert client.post("/v1/search", json=query(data, instance="another_instance_00")).status_code == 403
    assert client.post("/v1/search", json={**query(data), "user_id": 1}).status_code == 422


def test_course_and_source_isolation(system):
    store, index, client = system
    a, b = source(), source(2, course=68)
    publish(store, index, a)
    publish(store, index, b)
    hits = client.post("/v1/search", json=query(a)).json()["hits"]
    assert [h["source_id"] for h in hits] == [1]
    assert client.post("/v1/search", json=query(a, course_id=68)).json()["hits"] == []
    assert client.post("/v1/search", json=query(a, allowed=[dict(source_id=1, revision=1, content_hash="f" * 64)])).json()["hits"] == []


def test_changed_revision_is_hidden_until_publication(system):
    store, index, client = system
    a = source()
    publish(store, index, a)
    b = source(revision=2, text="Nouvelle version")
    store.enqueue(b)
    assert client.post("/v1/search", json=query(a)).json()["hits"] == []
    assert client.post("/v1/search", json=query(b)).json()["hits"] == []
    process(store, index, fake_embed, store.claim())
    assert "Nouvelle version" in client.post("/v1/search", json=query(b)).json()["hits"][0]["text"]


def test_out_of_order_job_cannot_publish(system):
    store, index, client = system
    old = source()
    oldid = store.enqueue(old)
    oldjob = store.claim()
    newer = source(revision=2)
    publish(store, index, newer)
    process(store, index, fake_embed, oldjob)
    assert store.get_job(oldid, INSTANCE)["status"] == "superseded"
    assert client.post("/v1/search", json=query(newer)).json()["hits"]


def test_delete_hides_immediately_and_cannot_be_resurrected(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    body = dict(instance=INSTANCE, course_id=67, revision=2)
    response = client.request("DELETE", "/v1/sources/1", json=body)
    assert response.status_code == 202
    assert client.post("/v1/search", json=query(data)).json()["hits"] == []
    with pytest.raises(Conflict):
        store.enqueue(data)
    process(store, index, fake_embed, store.claim())
    assert index.client.count(index.collection).count == 0


def test_duplicate_ingestion_and_hash_conflict(system):
    store, index, client = system
    data = source()
    first = store.enqueue(data)
    assert store.enqueue(data) == first
    conflicting = data.model_copy(update={"content_hash": "f" * 64})
    assert client.post("/v1/ingestions", json=conflicting.model_dump()).status_code == 409
    assert store.claim()["id"] == first
    assert store.claim() is None


def test_crash_recovery_and_retry(system):
    store, index, client = system
    data = source()
    job_id = store.enqueue(data)
    assert store.claim()
    store.recover()
    job = store.claim()
    assert job["id"] == job_id
    def broken(*args, **kwargs):
        raise RuntimeError("private content and secret must not be logged")
    process(store, index, broken, job)
    assert store.get_job(job_id, INSTANCE)["error"] == "processing_failed"
    assert store.enqueue(data) == job_id
    process(store, index, fake_embed, store.claim())
    assert store.get_job(job_id, INSTANCE)["status"] == "done"
    with store.connect() as db:
        assert db.execute("SELECT payload FROM jobs WHERE id=?", (job_id,)).fetchone()[0] == ""


def test_service_failure_returns_503_without_query(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    def broken(*args, **kwargs):
        raise RuntimeError("student private question")
    client.app.state.embed = broken
    response = client.post("/v1/search", json=query(data))
    assert response.status_code == 503
    assert "student" not in response.text


def test_revocation_during_search(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    def revoke(*args, **kwargs):
        store.enqueue(source(revision=2))
        return fake_embed(*args, **kwargs)
    client.app.state.embed = revoke
    assert client.post("/v1/search", json=query(data)).json()["hits"] == []


def test_similarity_threshold_is_not_rrf_probability(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    request = Search(**query(data))
    irrelevant = {"dense": [0., 1., 0.], "sparse": {"indices": [1], "values": [1.]}}
    assert index.search(request, store.permitted(request), irrelevant, 0.78) == []


def test_lexical_match_outside_dense_top20_is_not_lost(system):
    import math
    store, index, client = system
    refs = []
    for i in range(1, 23):
        data = source(source_id=i, text=f'Passage technique {i}')
        store.enqueue(data)
        job = store.claim()
        score = .9 if i == 22 else .99
        passage = {"text": f'Passage technique {i}', "dense": [score, math.sqrt(1 - score*score), 0.],
                   "sparse": {"indices": [999 if i == 22 else 1], "values": [1.]}}
        store.finish(job, lambda: index.replace(data.model_dump(), [passage]))
        refs.append(dict(source_id=i, revision=1, content_hash=data.content_hash))
    request = Search(**query(data, allowed=refs))
    embedding = {"dense": [1., 0., 0.], "sparse": {"indices": [999], "values": [1.]}}
    hits = index.search(request, store.permitted(request), embedding)
    assert any(h['source_id'] == 22 for h in hits)


def test_html_code_tables_and_untrusted_elements():
    text = html_blocks('<h2>TCP</h2><p>Un réseau</p><pre>if (x &lt; 3) {\n cout &lt;&lt; x;\n}</pre>'
                       '<table><tr><th>Port</th><th>Service</th></tr><tr><td>1883</td><td>MQTT</td></tr></table>'
                       '<script>secret</script><div hidden>hidden secret</div>')
    assert 'if (x < 3)' in text and 'cout << x' in text
    assert 'Port | Service\n1883 | MQTT' in text
    assert 'secret' not in text


def test_docx_paragraph_table_order():
    doc = Document()
    doc.add_paragraph("Avant")
    table = doc.add_table(rows=2, cols=2)
    table.cell(0, 0).text = "Port"
    table.cell(0, 1).text = "Service"
    table.cell(1, 0).text = "1883"
    table.cell(1, 1).text = "MQTT"
    doc.add_paragraph("Après")
    output = io.BytesIO()
    doc.save(output)
    text = extract({"format": "docx", "content": base64.b64encode(output.getvalue()).decode()})[0][1]
    assert text.index("Avant") < text.index("MQTT") < text.index("Après")


def test_pdf_without_text_requires_ocr():
    pdf = PdfWriter()
    pdf.add_blank_page(width=100, height=100)
    data = io.BytesIO()
    pdf.write(data)
    with pytest.raises(ValueError, match="pdf_needs_ocr"):
        extract({"format": "pdf", "content": base64.b64encode(data.getvalue()).decode()})


class WordTokenizer:
    def encode(self, text, **kwargs):
        return text.split()
    def decode(self, tokens):
        return " ".join(tokens)


def test_chunks_keep_small_code_block_and_mark_long_blocks():
    code = '```\nint main() {\n\n return 0;\n}\n```'
    result = list(chunks('# Fonctions\n\n' + code, WordTokenizer()))
    assert code in '\n'.join(result)
    result = list(chunks('mot ' * 1200, WordTokenizer()))
    assert len(result) > 2
    assert all(len(WordTokenizer().encode('passage: ' + text)) <= 440 for text in result)
    assert all('bloc long' in text for text in result)


def test_private_question_is_not_persisted(system):
    store, index, client = system
    data = source()
    publish(store, index, data)
    client.post('/v1/search', json=query(data, query='PRIVATE_STUDENT_QUESTION'))
    with store.connect() as db:
        dump = '\n'.join(db.iterdump())
    assert 'PRIVATE_STUDENT_QUESTION' not in dump


def fail_code(system, embed, **changes):
    store, index, client = system
    job_id = store.enqueue(source(**changes))
    process(store, index, embed, store.claim())
    return store.get_job(job_id, INSTANCE)["error"]


def test_windows_text_files_are_read():
    def read(raw):
        return extract({"format": "txt", "content": base64.b64encode(raw).decode()})[0][1]
    text = "Le réseau relie deux équipements : débit élevé."
    assert read(text.encode("cp1252")) == text
    assert read(text.encode("utf-16")) == text
    assert read(text.encode("utf-8-sig")) == text


def test_unreadable_documents_get_a_final_code(system):
    store, index, client = system
    for position, (kind, raw) in enumerate([("txt", b"\x00\x01\x02binaire"), ("pdf", b"%PDF-1.4 abime"), ("docx", b"PK abime")]):
        data = source(source_id=position + 1, kind=kind).model_copy(update={"content": base64.b64encode(raw).decode()})
        job_id = store.enqueue(data)
        process(store, index, fake_embed, store.claim())
        assert store.get_job(job_id, INSTANCE)["error"] == "unreadable_file"


def test_stopped_model_is_not_blamed_on_the_document(system):
    import httpx
    def stopped(*args, **kwargs):
        raise httpx.ConnectError("refused")
    def slow(*args, **kwargs):
        raise httpx.ReadTimeout("slow")
    assert fail_code(system, stopped) == "service_unavailable"
    assert fail_code(system, slow, source_id=2) == "processing_failed"


def test_document_that_kills_the_worker_leaves_the_queue(system):
    store, index, client = system
    poison, healthy = store.enqueue(source()), store.enqueue(source(source_id=2))
    for _ in range(3):
        assert store.claim()["id"] == poison
        store.recover()
    assert store.get_job(poison, INSTANCE)["error"] == "unreadable_file"
    assert store.claim()["id"] == healthy
    # Une reprise demandée par Moodle repart de zéro.
    assert store.enqueue(source()) == poison
    assert store.get_job(poison, INSTANCE)["status"] == "queued"


def test_existing_database_is_upgraded(tmp_path):
    import sqlite3
    db = sqlite3.connect(tmp_path / "old.sqlite")
    db.execute("""CREATE TABLE jobs (id INTEGER PRIMARY KEY, instance TEXT, source_id INTEGER, revision INTEGER,
        hash TEXT, payload TEXT, status TEXT, error TEXT DEFAULT '', updated REAL, UNIQUE(instance, source_id, revision))""")
    db.execute("INSERT INTO jobs VALUES (1, 'i', 1, 1, 'h', '', 'done', '', 0)")
    db.commit()
    db.close()
    for _ in range(2):
        assert Store(tmp_path / "old.sqlite").get_job(1, "i")["status"] == "done"
