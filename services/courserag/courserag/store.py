"""Durable jobs and publication fence. One worker; transactions fence stale jobs."""
import json
import sqlite3
import time
from contextlib import contextmanager
from pathlib import Path


class Conflict(ValueError):
    pass


class Store:
    def __init__(self, path):
        self.path = str(path)
        Path(path).parent.mkdir(parents=True, exist_ok=True)
        with self.connect() as db:
            db.executescript("""
                PRAGMA journal_mode=WAL;
                CREATE TABLE IF NOT EXISTS sources (
                  instance TEXT, source_id INTEGER, course_id INTEGER, revision INTEGER,
                  hash TEXT, published INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0,
                  PRIMARY KEY(instance, source_id));
                CREATE TABLE IF NOT EXISTS jobs (
                  id INTEGER PRIMARY KEY, instance TEXT, source_id INTEGER, revision INTEGER,
                  hash TEXT, payload TEXT, status TEXT, error TEXT DEFAULT '', updated REAL,
                  UNIQUE(instance, source_id, revision));
            """)
            # L'API et le worker ouvrent la base en même temps au démarrage.
            db.execute("BEGIN IMMEDIATE")
            if "crashes" not in {r["name"] for r in db.execute("PRAGMA table_info(jobs)")}:
                db.execute("ALTER TABLE jobs ADD COLUMN crashes INTEGER DEFAULT 0")

    @contextmanager
    def connect(self):
        db = sqlite3.connect(self.path, timeout=10)
        db.row_factory = sqlite3.Row
        try:
            with db:
                yield db
        finally:
            db.close()

    def enqueue(self, data, deleted=False):
        payload = data.model_dump() if hasattr(data, "model_dump") else dict(data)
        key = (payload["instance"], payload["source_id"])
        revision = payload["revision"]
        content_hash = payload.get("content_hash", "deleted")
        payload["deleted"] = deleted
        with self.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            old = db.execute("SELECT * FROM sources WHERE instance=? AND source_id=?", key).fetchone()
            if old and (revision < old["revision"] or
                        (revision == old["revision"] and (old["hash"] != content_hash or
                         old["course_id"] != payload["course_id"]))):
                raise Conflict("stale_or_conflicting_revision")
            job = db.execute("SELECT * FROM jobs WHERE instance=? AND source_id=? AND revision=?",
                             (*key, revision)).fetchone()
            if job:
                # A retry after a transient failure is idempotent and reuses the same job.
                if job["status"] == "failed":
                    db.execute("UPDATE jobs SET status='queued', error='', crashes=0, payload=?, updated=? WHERE id=?",
                               (json.dumps(payload), time.time(), job["id"]))
                return job["id"]
            db.execute("""INSERT INTO sources VALUES (?,?,?,?,?,0,?)
                ON CONFLICT(instance,source_id) DO UPDATE SET course_id=excluded.course_id,
                revision=excluded.revision, hash=excluded.hash, published=0, deleted=excluded.deleted""",
                       (*key, payload["course_id"], revision, content_hash, int(deleted)))
            cur = db.execute("INSERT INTO jobs(instance,source_id,revision,hash,payload,status,updated) "
                             "VALUES(?,?,?,?,?,'queued',?)",
                             (*key, revision, content_hash, json.dumps(payload), time.time()))
            return cur.lastrowid

    def get_job(self, job_id, instance):
        with self.connect() as db:
            row = db.execute("SELECT id,revision,status,error FROM jobs WHERE id=? AND instance=?",
                             (job_id, instance)).fetchone()
            return dict(row) if row else None

    def claim(self):
        with self.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("SELECT * FROM jobs WHERE status='queued' ORDER BY id LIMIT 1").fetchone()
            if not row:
                return None
            db.execute("UPDATE jobs SET status='running',updated=? WHERE id=?", (time.time(), row["id"]))
            return dict(row)

    def recover(self):
        # Called once by the singleton worker at startup, never by the API.
        with self.connect() as db:
            db.execute("UPDATE jobs SET crashes=crashes+1, status='queued' WHERE status='running'")
            # Un document qui fait tomber le worker à chaque essai bloquerait toute la file.
            db.execute("UPDATE jobs SET status='failed', error='unreadable_file', payload='', updated=? "
                       "WHERE status='queued' AND crashes>=3", (time.time(),))

    def current(self, job):
        with self.connect() as db:
            row = db.execute("SELECT revision FROM sources WHERE instance=? AND source_id=?",
                             (job['instance'], job['source_id'])).fetchone()
            return row is not None and row['revision'] == job['revision']

    def finish(self, job, publish, error=""):
        with self.connect() as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("SELECT * FROM sources WHERE instance=? AND source_id=?",
                             (job["instance"], job["source_id"])).fetchone()
            current = row and row["revision"] == job["revision"]
            status = "failed" if error else "done" if current else "superseded"
            if current and not error:
                # Hold publication fence during Qdrant mutation. API deletes/new jobs wait.
                publish()
                db.execute("UPDATE sources SET published=revision WHERE instance=? AND source_id=?",
                           (job["instance"], job["source_id"]))
            db.execute("UPDATE jobs SET status=?,error=?,payload='',updated=? WHERE id=?",
                       (status, error, time.time(), job["id"]))

    def permitted(self, request):
        with self.connect() as db:
            rows = db.execute("SELECT * FROM sources WHERE instance=? AND course_id=? AND deleted=0 "
                              "AND revision=published", (request.instance, request.course_id)).fetchall()
        live = {(r["source_id"], r["revision"], r["hash"]) for r in rows}
        return [r for r in request.allowed if (r.source_id, r.revision, r.content_hash) in live]
