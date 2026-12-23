"""Règle de réussite des tests, avec un vrai noyau Python local et sans Docker."""
import importlib.util
import json
import tempfile
from pathlib import Path
import nbformat
import pytest
from jupyter_core.utils import run_sync
from notebook_service.contracts import bundle, reconstruct
from notebook_service.runner import alerts, score

spec = importlib.util.spec_from_file_location('execute_in_container', Path(__file__).parents[1] / 'images/execute.py')
container = importlib.util.module_from_spec(spec)
spec.loader.exec_module(container)

TWO_TESTS = ['assert add(2, 3) == 5', 'assert add(-2, 2) == 0']


def run(answer, tests=TWO_TESTS, cell_timeout=4, copy_timeout=60):
    def cell(source, **meta):
        return {'cell_type': 'code', 'id': meta['grade_id'], 'source': source, 'outputs': [], 'execution_count': None,
                'metadata': {'nbgrader': {'schema_version': 3, **meta}}}
    nb = {'nbformat': 4, 'nbformat_minor': 5, 'metadata': {'moodle_stopped': 'forged'}, 'cells': [
        cell(answer, grade_id='answer', solution=True, grade=False)] + [
        cell(source, grade_id=f'test{i}', solution=False, grade=True, points=5) for i, source in enumerate(tests)]}
    executed = nbformat.from_dict(json.loads(json.dumps(nb)))
    with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as folder:
        km = container.kernel_manager(str(Path(folder) / 'kernel.json'))
        written = Path(km.connection_file).read_text()
        try:
            container.execute(executed, km, cell_timeout, copy_timeout)
            # Réécrit au démarrage, le fichier ne serait plus lisible par le noyau dans le conteneur.
            assert Path(km.connection_file).read_text() == written
        finally:
            run_sync(km.shutdown_kernel)(now=True)
    return score(nb, json.loads(nbformat.writes(executed)))


def passed(result):
    return [t['passed'] for t in result['tests']]


def test_correct_and_wrong_answers():
    result = run('def add(a, b): return a + b')
    assert passed(result) == [True, True] and result['score'] == 100 and result['stopped'] is None
    assert run('def add(a, b): return a * b')['score'] == 0


@pytest.mark.parametrize('body', [
    '    while True: pass',
    # Débutant qui veut tout rattraper : l'arrêt en fin de délai est avalé lui aussi.
    '    while True:\n        try:\n            x = int(input()); break\n        except:\n            pass',
])
def test_endless_answer_fails_its_tests(body):
    result = run('def add(a, b):\n' + body, cell_timeout=2)
    assert result['score'] == 0 and passed(result) == [False, False]


def test_silenced_error_display_is_not_a_success():
    result = run('get_ipython().showtraceback = lambda *a, **k: None\ndef add(a, b): return 42')
    assert result['score'] == 0


def test_answer_that_stops_python_fails_the_remaining_tests():
    result = run('import os\ndef add(a, b):\n    if a < 0: os._exit(0)\n    return a + b')
    assert passed(result) == [True, False] and result['stopped'] == 'kernel' and result['score'] == 50


def test_total_time_is_graded_instead_of_failing_the_job():
    slow = 'import time\ndef add(a, b):\n    time.sleep(2)\n    return a + b'
    result = run(slow, tests=TWO_TESTS * 4, cell_timeout=10, copy_timeout=5)
    assert result['stopped'] == 'time' and passed(result)[0] is True and passed(result)[-1] is False


def test_result_of_an_older_image_is_refused():
    nb = {'cells': [{'cell_type': 'code', 'metadata': {'nbgrader': {'grade': True, 'points': 1, 'grade_id': 't'}}}]}
    with pytest.raises(RuntimeError, match='older than this service'):
        score(nb, {'cells': [{'execution_count': 1, 'outputs': [], 'metadata': {}}]})


def test_teacher_is_told_about_answers_touching_error_display():
    sample = json.loads((Path(__file__).parents[3] / 'skills/moodle-ciel/templates/notebook/bundle.json').read_text(encoding='utf-8'))
    master = bundle(sample)['master']
    student = json.loads(json.dumps(master))
    student['cells'][1]['source'] = 'import sys\nsys.excepthook = None\nget_ipython()'
    copy = reconstruct(master, student)
    assert alerts(copy, {'outils.py': b'x = 1', 'aide.py': b'ip.showtraceback = f'}) == [
        {'place': 'answer_add', 'words': ['excepthook', 'get_ipython']}, {'place': 'aide.py', 'words': ['showtraceback']}]
    assert alerts(reconstruct(master, master), {'data.csv': b'get_ipython'}) == []
