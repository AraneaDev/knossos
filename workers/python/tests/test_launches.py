"""An argv a Python file builds names the file the process runs."""

from __future__ import annotations

from types import ModuleType


def _launched(contributions: list[dict]) -> list[tuple[str, str]]:
    return sorted(
        (edge["source"], edge["target"])
        for item in contributions
        for edge in item["edges"]
        if edge["kind"] == "launches"
    )


def test_an_argv_naming_an_interpreter_and_a_path_launches_that_path(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "runner.py": (
                "import subprocess, sys\n"
                "from pathlib import Path\n"
                "ROOT = Path(__file__).parent\n"
                "def start():\n"
                "    subprocess.run([sys.executable, '-I', str(ROOT / 'workers' / 'worker.py')])\n"
                "    subprocess.Popen(['node', '--expose-gc', 'js/worker.js'])\n"
                "    subprocess.run([str(ROOT) + '/bin/tool', '--quiet'])\n"
                "    subprocess.run(['node', '--version'])\n"
                "    labels = ['--flag', 'not/an/argv.txt']\n"
                "    subprocess.run(['python3', 'run.py'])\n"
                "    subprocess.run(['bash', 'deploy'])\n"
            ),
        }
    )
    edge = next(
        edge for item in scan_collect(root, ["runner.py"]) for edge in item["edges"] if edge["kind"] == "launches"
    )
    assert edge["confidence"] == "probable"
    assert edge["attributes"] == {"speculative": True}
    assert _launched(scan_collect(root, ["runner.py"])) == [
        ("py:function:runner.start", "py:launched_file:bin/tool"),
        ("py:function:runner.start", "py:launched_file:js/worker.js"),
        ("py:function:runner.start", "py:launched_file:run.py"),
        ("py:function:runner.start", "py:launched_file:workers/worker.py"),
    ]


def test_a_path_joined_by_an_f_string_or_os_path_join_is_read(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "runner.py": (
                "import os, subprocess\n"
                "ROOT = os.path.dirname(__file__)\n"
                "def start(name):\n"
                "    subprocess.run([f'{ROOT}/bin/tool', '--quiet'])\n"
                "    subprocess.run(['python3', os.path.join(ROOT, 'jobs', 'run.py')])\n"
                "    subprocess.run([os.path.join('only', 'literals.py')])\n"
                "    subprocess.run([f'{ROOT}/{name}'])\n"
                "    subprocess.run(['python3', ROOT / name])\n"
                "    subprocess.run(['python3', name + 1])\n"
            ),
        }
    )
    assert _launched(scan_collect(root, ["runner.py"])) == [
        ("py:function:runner.start", "py:launched_file:bin/tool"),
        ("py:function:runner.start", "py:launched_file:jobs/run.py"),
    ]


def test_a_file_loaded_by_path_is_launched_by_the_function_that_loads_it(
    worker: ModuleType, project, scan_collect
) -> None:
    root = project(
        {
            "backend/tests/unit/test_guard.py": (
                "import importlib.util, runpy, subprocess, sys\n"
                "from importlib.machinery import SourceFileLoader\n"
                "from pathlib import Path\n"
                "_REPO = Path(__file__).resolve().parents[3]\n"
                "_SCRIPT = _REPO / 'scripts' / 'check-guard'\n"
                "def _load():\n"
                "    loader = SourceFileLoader('guard', str(_SCRIPT))\n"
                "def _spec():\n"
                "    importlib.util.spec_from_file_location('tool', _REPO / 'tools' / 'tool.py')\n"
                "def _run():\n"
                "    runpy.run_path(path_name='scripts/run-me')\n"
                "def test_cli():\n"
                "    subprocess.run([sys.executable, str(_SCRIPT), '--check'], check=True)\n"
                "def test_unknown(path):\n"
                "    importlib.util.spec_from_file_location('x', path)\n"
                "    runpy.run_path('no-directory')\n"
            ),
        }
    )
    assert _launched(scan_collect(root, ["backend/tests/unit/test_guard.py"])) == [
        ("py:function:backend.tests.unit.test_guard._load", "py:launched_file:scripts/check-guard"),
        ("py:function:backend.tests.unit.test_guard._run", "py:launched_file:scripts/run-me"),
        ("py:function:backend.tests.unit.test_guard._spec", "py:launched_file:tools/tool.py"),
        ("py:function:backend.tests.unit.test_guard.test_cli", "py:launched_file:scripts/check-guard"),
    ]


def test_a_path_loader_import_spelled_from_its_module_is_read(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "loader.py": (
                "from importlib.util import spec_from_file_location\n"
                "from runpy import run_path\n"
                "def load():\n"
                "    spec_from_file_location('a', location='bin/a')\n"
                "    run_path('bin/b.py')\n"
            ),
        }
    )
    assert _launched(scan_collect(root, ["loader.py"])) == [
        ("py:function:loader.load", "py:launched_file:bin/a"),
        ("py:function:loader.load", "py:launched_file:bin/b.py"),
    ]
