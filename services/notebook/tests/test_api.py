import importlib
import json
from pathlib import Path
import pytest
from fastapi.testclient import TestClient


@pytest.fixture
def api(tmp_path, monkeypatch):
    monkeypatch.setenv('STATE_ROOT', str(tmp_path))
    monkeypatch.setenv('SERVICE_TOKEN', 's' * 48)
    monkeypatch.setenv('ROLE', 'grader')
    import notebook_service.api as module
    importlib.reload(module)
    # No lifespan: these contract tests never run Docker or student code.
    return TestClient(module.app), module


def test_private_api_refuses_missing_and_wrong_tokens(api):
    client, _ = api
    assert client.get('/v1/health').status_code == 401
    assert client.get('/v1/health', headers={'Authorization': 'Bearer wrong'}).status_code == 401
    assert client.get('/v1/health', headers={'Authorization': 'Bearer ' + 's' * 48}).status_code == 200


def test_validation_job_can_be_polled_and_is_idempotent(api):
    client, _ = api
    bundle = json.loads((Path(__file__).parents[3] / 'skills/moodle-ciel/templates/notebook/bundle.json').read_text(encoding='utf-8'))
    headers = {'Authorization': 'Bearer ' + 's' * 48, 'Idempotency-Key': 'assignment-1-v1'}
    response = client.post('/v1/jobs', headers=headers, json={'kind': 'validate', 'payload': {'bundle': bundle}})
    assert response.status_code == 200, response.text
    ident = response.json()['id']
    assert client.post('/v1/jobs', headers=headers, json={'kind': 'validate', 'payload': {'bundle': bundle}}).json()['id'] == ident
    polled = client.get('/v1/jobs/' + ident, headers=headers).json()
    assert polled['status'] == 'queued'
    assert 'payload' not in polled


def test_workspace_requires_preprovisioned_quota(api, tmp_path, monkeypatch):
    _, module = api
    monkeypatch.setenv('WORKSPACE_ROOT', str(tmp_path / 'slots'))
    identity = {'site': 'school', 'userid': 1, 'cmid': 2, 'version': 3, 'teacher': False}
    with pytest.raises(Exception, match='No quota-limited'):
        module.workspace(identity)


def test_workspaces_keep_identity_and_never_reuse_untracked_files(api, tmp_path, monkeypatch):
    _, module = api
    root = tmp_path / 'slots'
    root.mkdir()
    for slot in range(3):
        (root / str(slot)).mkdir()
        (root / f'{slot}.quota').touch()
    (root / '0' / 'private.txt').write_text('existing untracked work')
    monkeypatch.setenv('WORKSPACE_ROOT', str(root))
    identity = {'site': 'school', 'userid': 1, 'cmid': 2, 'version': 3, 'teacher': False}
    assert module.workspace(identity) == (root / '1', True)
    assert module.workspace(identity) == (root / '1', True)  # Resume interrupted initialization.
    with module.store.connect() as db:
        db.execute('UPDATE slots SET initialized=1 WHERE slot=1')
    assert module.workspace(identity) == (root / '1', False)
    assert module.workspace({**identity, 'userid': 2}) == (root / '2', True)
    with pytest.raises(Exception, match='No quota-limited'):
        module.workspace({**identity, 'version': 4})


def test_capture_leaves_out_unexpected_files_and_names_them(api, tmp_path, monkeypatch):
    client, module = api
    root = tmp_path / 'slots' / '0'
    for name in ('assignment.ipynb', 'outils.py', 'données.csv', 'Sans titre.ipynb', 'notes.md', 'sous/x.csv',
                 '__pycache__/outils.cpython-312.pyc', '.ipynb_checkpoints/assignment-checkpoint.ipynb'):
        (root / name).parent.mkdir(parents=True, exist_ok=True)
        (root / name).write_text('contenu', encoding='utf-8')
    monkeypatch.setenv('WORKSPACE_ROOT', str(tmp_path / 'slots'))

    async def stopped(username):
        pass
    monkeypatch.setattr(module, 'stop', stopped)
    module.store.session('lease', 'm-1', {'slot': '0'})
    headers = {'Authorization': 'Bearer ' + 's' * 48}
    response = client.post('/v1/capture', headers=headers, json={'lease': 'lease'})
    assert response.status_code == 200, response.text
    assert sorted(response.json()['files']) == ['assignment.ipynb', 'outils.py', 'sous/x.csv']
    assert response.json()['ignored'] == ['Sans titre.ipynb', 'données.csv', 'notes.md']
    # Rien à rendre : Moodle explique qu'il manque le notebook, au lieu d'une panne.
    for name in ('assignment.ipynb', 'outils.py', 'sous/x.csv'):
        (root / name).unlink()
    assert client.post('/v1/capture', headers=headers, json={'lease': 'lease'}).json()['files'] == {}


@pytest.fixture
def clock(monkeypatch):
    """Attentes supprimées ; la boucle testée s'arrête au bout de quelques tours."""
    import asyncio
    turns = []

    async def sleep(seconds):
        turns.append(seconds)
        if len(turns) > 6:
            raise asyncio.CancelledError
    monkeypatch.setattr(asyncio, 'sleep', sleep)
    return turns


def test_grader_survives_a_full_disk_and_health_tells_it(api, monkeypatch, clock):
    import asyncio
    import sqlite3
    client, module = api
    import notebook_service.runner as runner
    monkeypatch.setattr(runner, 'run_job', lambda job: {'score': 70})
    ident = module.store.enqueue('grade-1', 'grade', {'attempt': 1})
    claim, finish, failures = module.store.claim, module.store.finish, []

    def broken(real):
        def call(*args, **kwargs):
            if failures.count(real.__name__) < 2:
                failures.append(real.__name__)
                raise sqlite3.OperationalError('database or disk is full')
            return real(*args, **kwargs)
        return call
    monkeypatch.setattr(module.store, 'claim', broken(claim))
    monkeypatch.setattr(module.store, 'finish', broken(finish))
    with pytest.raises(asyncio.CancelledError):
        asyncio.run(module.worker())
    assert module.store.get(ident)['result'] == {'score': 70}
    assert module.background['last_error']['type'] == 'OperationalError'
    headers = {'Authorization': 'Bearer ' + 's' * 48}
    assert client.get('/v1/health', headers=headers).json()['status'] == 'ok'
    module.background['last_ok'] = 0
    assert client.get('/v1/health', headers=headers).json()['status'] == 'degraded'


def test_session_check_survives_a_database_error(api, monkeypatch, clock):
    import asyncio
    import sqlite3
    _, module = api
    module.store.session('lease', 'm-1', {'slot': '0'})
    sessions, stops, failures = module.store.sessions, [], []

    def flaky():
        if len(failures) < 2:
            failures.append(1)
            raise sqlite3.OperationalError('disk I/O error')
        return sessions()

    async def refused(action, data):
        return {'allowed': False}

    async def stop(username):
        stops.append(username)
    monkeypatch.setattr(module.store, 'sessions', flaky)
    monkeypatch.setattr(module, 'moodle', refused)
    monkeypatch.setattr(module, 'stop', stop)
    with pytest.raises(asyncio.CancelledError):
        asyncio.run(module.leases())
    assert stops == ['m-1'] and sessions() == []
