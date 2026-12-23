"""Executed ONLY in the disposable, offline, unprivileged grading container."""
import os
import time
import signal
from pathlib import Path
import nbformat
from nbclient import NotebookClient
from nbclient.exceptions import DeadKernelError
from jupyter_client import AsyncKernelManager
from jupyter_core.utils import run_sync


class OutOfTime(Exception):
    """Le temps total de la copie est épuisé."""


def kernel_manager(connection_file, **options):
    """Noyau à lancer, avec un fichier de connexion que l'UID 1000 peut lire."""
    # cache_ports : sinon le démarrage choisit d'autres ports et réécrit le fichier, lisible par root seul.
    km = AsyncKernelManager(connection_file=connection_file, cache_ports=False, **options)
    km.write_connection_file()
    os.chmod(km.connection_file, 0o644)
    return km


def execute(nb, km, cell_timeout, copy_timeout, **start_options):
    """Run every cell and record what the kernel itself answered for each of them.

    Le gestionnaire de noyau doit être asynchrone : l'autre attend sans limite le prochain affichage,
    et une boucle sans fin ne serait jamais interrompue.

    Le numéro d'exécution et l'absence d'erreur affichée ne prouvent rien : une cellule bloquée ou
    un noyau arrêté n'affichent rien. Seule une réponse « ok » du noyau vaut une exécution réussie.
    Returns None, 'kernel' (le noyau s'est arrêté) or 'time'.
    """
    deadline = None
    states = {}

    def remaining():
        return deadline - time.monotonic()

    def start(cell, cell_index):
        nonlocal deadline
        if deadline is None:
            deadline = time.monotonic() + copy_timeout  # Le démarrage du noyau n'est pas décompté.
        if remaining() <= 0:
            raise OutOfTime

    def executed(cell, cell_index, execute_reply):
        states[cell_index] = 'ok' if execute_reply['content'].get('status') == 'ok' else 'error'

    client = NotebookClient(nb, km=km, allow_errors=True, interrupt_on_timeout=True, timeout=cell_timeout,
                            timeout_func=lambda cell: max(1, min(cell_timeout, remaining())),
                            error_on_timeout={"ename": "Timeout", "evalue": "Cell time limit", "traceback": []},
                            on_cell_start=start, on_cell_executed=executed)
    stopped = None
    try:
        client.execute(**start_options)
    except DeadKernelError:
        stopped = 'kernel'
    except OutOfTime:
        stopped = 'time'
    for index, cell in enumerate(nb.cells):
        # Toujours réécrit : la valeur ne doit jamais venir du sujet ni de la copie.
        cell.metadata['moodle_state'] = states.get(index, 'not_run')
        if cell.cell_type == "code":
            # Keep bounded output; hidden test details are removed by the controller.
            cell.outputs = [o for o in cell.outputs if o.output_type == "error"]
    nb.metadata['moodle_stopped'] = stopped
    return stopped


def main():
    copy_timeout = int(os.environ.get('COPY_TIMEOUT', '300'))
    # PID 1 exits even if the integration service disappears while the kernel is running.
    # Sans gestionnaire, le noyau Linux ignore ce signal pour le processus 1.
    signal.signal(signal.SIGALRM, lambda *_: os._exit(1))
    signal.alarm(copy_timeout + 30)
    for _ in range(100):
        if Path("/input/ready").exists():
            break
        time.sleep(.1)
    else:
        raise RuntimeError("Missing input")
    nb = nbformat.read("/input/assignment.ipynb", as_version=4)
    km = kernel_manager('/tmp/kernel.json', kernel_name='grading')
    execute(nb, km, int(os.environ.get("CELL_TIMEOUT", 60)), copy_timeout, cwd='/work')
    nbformat.write(nb, "/results/executed.ipynb")
    try:
        run_sync(km.shutdown_kernel)(now=True)
    except Exception:
        pass  # Résultat déjà écrit ; le contrôleur supprime le conteneur, noyau compris.
    Path('/results/complete').touch()
    # Keep tmpfs mounted until the controller has collected the result and removes us.
    signal.alarm(0)
    time.sleep(360)


if __name__ == '__main__':
    main()
