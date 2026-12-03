"""pytest's ``python_files``, read from the config file ``pythonpath`` is read from, decides which modules are tests.

Only a module pytest collects is governed by the ``conftest.py`` files over
it: their ``sys.path`` edits reach its imports, and their path-loading
fixtures bind its test functions' parameters. ``python_files`` replaces
pytest's defaults, ``test_*.py`` and ``*_test.py``, rather than adding to
them (``_pytest/python.py``, ``pytest_collect_file``, pytest 9.2).
"""

from __future__ import annotations

import importlib
from types import ModuleType
from typing import Any

import pytest

CONFTEST = "import sys\nfrom pathlib import Path\n\nsys.path.insert(0, str(Path(__file__).parent / 'helpers'))\n"
HELPER = "def help_out():\n    return 1\n"
TEST = "import helper_mod\n\n\ndef test_x():\n    assert helper_mod.help_out() == 1\n"
FIXTURE_CONFTEST = """\
import importlib.util
from pathlib import Path

import pytest

TOOL = Path(__file__).resolve().parents[1] / "bin" / "tool.py"


@pytest.fixture
def tool():
    spec = importlib.util.spec_from_file_location("tool", TOOL)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module
"""
FIXTURE_TEST = "def test_it(tool):\n    assert tool.run() == 1\n"


def _config(worker: ModuleType) -> Any:
    # The worker puts its package on the path; the reader is one of its modules.
    del worker
    return importlib.import_module("knossos_python.pytest_config")


def _contribution(contributions: list[dict], file: str) -> dict:
    [contribution] = [item for item in contributions if item["owner_key"] == f"knossos.python:file:{file}"]
    return contribution


def _imports(contributions: list[dict], file: str) -> set[str]:
    return {edge["target"] for edge in _contribution(contributions, file)["edges"] if edge["kind"] == "imports"}


def _targets(contributions: list[dict], file: str) -> set[str]:
    return {edge["target"] for edge in _contribution(contributions, file)["edges"]}


def _scan(project: Any, scan_collect: Any, files: dict[str, str]) -> list[dict]:
    root = project(files)
    return scan_collect(root, sorted(name for name in files if name.endswith(".py")))


def test_a_custom_pattern_puts_a_conftest_path_on_its_modules(project: Any, scan_collect: Any) -> None:
    """``python_files = check_*.py``: ``check_foo.py``'s ``import helper_mod`` finds the conftest's directory."""
    files = {
        "pytest.ini": "[pytest]\npython_files = check_*.py\n",
        "tests/conftest.py": CONFTEST,
        "tests/helpers/helper_mod.py": HELPER,
        "tests/unit/check_foo.py": TEST,
    }
    contributions = _scan(project, scan_collect, files)
    assert "py:module:tests.helpers.helper_mod" in _imports(contributions, "tests/unit/check_foo.py")
    assert "py:function:tests.helpers.helper_mod.help_out" in _targets(contributions, "tests/unit/check_foo.py")


def test_a_custom_pattern_binds_path_loaded_fixtures(project: Any, scan_collect: Any) -> None:
    """``check_foo.py``'s ``tool`` parameter is the module the conftest's ``tool`` fixture loads."""
    files = {
        "pyproject.toml": '[tool.pytest.ini_options]\npython_files = ["check_*.py"]\n',
        "tests/conftest.py": FIXTURE_CONFTEST,
        "bin/tool.py": "def run():\n    return 1\n",
        "tests/check_foo.py": FIXTURE_TEST,
    }
    contributions = _scan(project, scan_collect, files)
    assert "py:function:bin.tool.run" in _targets(contributions, "tests/check_foo.py")


def test_the_setting_replaces_the_defaults(project: Any, scan_collect: Any) -> None:
    """Under ``python_files = check_*.py`` a ``test_*.py`` module is no test: no conftest path, no fixtures."""
    files = {
        "tox.ini": "[pytest]\npython_files =\n    check_*.py\n",
        "tests/conftest.py": CONFTEST,
        "tests/helpers/helper_mod.py": HELPER,
        "tests/unit/test_x.py": TEST,
    }
    contributions = _scan(project, scan_collect, files)
    assert _imports(contributions, "tests/unit/test_x.py") == {"py:module:helper_mod"}

    fixtures = {
        "tox.ini": "[pytest]\npython_files = check_*.py\n",
        "tests/conftest.py": FIXTURE_CONFTEST,
        "bin/tool.py": "def run():\n    return 1\n",
        "tests/test_it.py": FIXTURE_TEST,
    }
    contributions = _scan(project, scan_collect, fixtures)
    assert "py:function:bin.tool.run" not in _targets(contributions, "tests/test_it.py")


@pytest.mark.parametrize(
    ("config", "governed", "ungoverned"),
    [
        # pytest.ini is read first: its patterns win over the pyproject's.
        (
            {
                "pytest.ini": "[pytest]\npython_files = check_*.py\n",
                "pyproject.toml": '[tool.pytest.ini_options]\npython_files = ["spec_*.py"]\n',
            },
            "check_a.py",
            "spec_a.py",
        ),
        # A pytest.ini naming no python_files is still the configuration: the defaults hold.
        (
            {"pytest.ini": "[pytest]\n", "pyproject.toml": '[tool.pytest.ini_options]\npython_files = ["spec_*.py"]\n'},
            "test_a.py",
            "spec_a.py",
        ),
        # A pyproject without a pytest table is passed over for tox.ini.
        (
            {"pyproject.toml": "[tool.ruff]\nline-length = 1\n", "tox.ini": "[pytest]\npython_files = spec_*.py\n"},
            "spec_a.py",
            "test_a.py",
        ),
    ],
)
def test_the_first_config_file_holding_a_pytest_section_wins(
    worker: ModuleType, project: Any, config: dict[str, str], governed: str, ungoverned: str
) -> None:
    """Only the configuration pytest reads decides the patterns."""
    root = project({**config, "tests/conftest.py": CONFTEST, "tests/helpers/helper_mod.py": HELPER})
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.layout.is_test_module(f"tests/{governed}")
    assert not index.layout.is_test_module(f"tests/{ungoverned}")
    assert index.conftests.path_directories(f"tests/{ungoverned}") == []


def test_an_undeclared_directory_stays_unresolved(project: Any, scan_collect: Any) -> None:
    """A custom pattern governs a module, but a directory no conftest adds is still on no path."""
    test = "import helper_mod\nimport other_mod\n\n\ndef check_x():\n    pass\n"
    files = {
        "pytest.ini": "[pytest]\npython_files = check_*.py\n",
        "tests/conftest.py": CONFTEST,
        "tests/helpers/helper_mod.py": HELPER,
        "other/other_mod.py": HELPER,
        "tests/check_x.py": test,
    }
    contributions = _scan(project, scan_collect, files)
    assert _imports(contributions, "tests/check_x.py") == {
        "py:module:tests.helpers.helper_mod",
        "py:module:other_mod",
    }


@pytest.mark.parametrize(
    ("name", "body", "patterns"),
    [
        ("pytest.ini", "[pytest]\npython_files = check_*.py  *_check.py\n", ("check_*.py", "*_check.py")),
        ("tox.ini", "[pytest]\npython_files =\n    check_*.py\n    spec_*.py\n", ("check_*.py", "spec_*.py")),
        ("setup.cfg", "[tool:pytest]\npython_files = check_*.py\n", ("check_*.py",)),
        ("pytest.toml", '[pytest]\npython_files = ["check_*.py"]\n', ("check_*.py",)),
        ("pyproject.toml", '[tool.pytest]\npython_files = ["check_*.py"]\n', ("check_*.py",)),
        (
            "pyproject.toml",
            '[tool.pytest.ini_options]\npython_files = "check_*.py spec_*.py"\n',
            ("check_*.py", "spec_*.py"),
        ),
        ("pyproject.toml", '[tool.pytest.ini_options]\npython_files = ["check_*.py"]\n', ("check_*.py",)),
        # An empty setting is one pytest collects no module by.
        ("pytest.ini", "[pytest]\npython_files =\n", ()),
        # pytest makes any other ini_options value its string: `3` is a pattern no module matches.
        ("pyproject.toml", "[tool.pytest.ini_options]\npython_files = 3\n", ("3",)),
        # Absent, or what pytest refuses: nothing declared, so the defaults.
        ("pytest.ini", "[pytest]\npythonpath = src\n", None),
        ("pytest.ini", "[pytest]\npython_files = 'check_*.py\n", None),
        ("pytest.toml", '[pytest]\npython_files = "check_*.py"\n', None),
        ("pyproject.toml", '[tool.pytest.ini_options]\npython_files = ["check_*.py", 3]\n', None),
        ("pytest.toml", "[pytest\n", None),
    ],
)
def test_python_files_is_parsed_as_pytest_parses_it(
    worker: ModuleType, name: str, body: str, patterns: tuple[str, ...] | None
) -> None:
    """Space- or line-separated in INI (``shlex.split``), a list in TOML, a string or a list in ``ini_options``."""
    settings = _config(worker).pytest_settings(name, body.encode())
    assert settings is not None
    assert settings.python_files == patterns
    assert settings.patterns == (("test_*.py", "*_test.py") if patterns is None else patterns)


@pytest.mark.parametrize(
    ("relative", "patterns", "expected"),
    [
        ("tests/test_a.py", ("test_*.py", "*_test.py"), True),
        ("tests/a_test.py", ("test_*.py", "*_test.py"), True),
        ("tests/conftest.py", ("test_*.py", "*_test.py"), False),
        ("tests/test_a.txt", ("test_*",), False),
        ("tests/check_a.py", ("check_*",), True),
        ("tests/Test_a.py", ("test_*.py",), False),
        # A pattern with a separator matches the path, any directories before it.
        ("tests/unit/check_a.py", ("unit/check_*.py",), True),
        ("tests/unit/check_a.py", ("tests/*.py",), True),
        ("tests/check_a.py", ("unit/check_*.py",), False),
        ("unit/check_a.py", ("unit/check_*.py",), True),
        ("tests/unit/check_a.py", ("/tests/unit/check_*.py",), False),
    ],
)
def test_patterns_match_as_pytest_matches_them(
    worker: ModuleType, relative: str, patterns: tuple[str, ...], expected: bool
) -> None:
    """``fnmatch`` on the name, or on the path when the pattern holds a ``/`` (``fnmatch_ex``)."""
    assert _config(worker).is_test_module(relative, patterns) is expected


CHECK_TEST = "def test_it():\n    assert 1 + 1 == 2\n"


def _kinds(contributions: list[dict], file: str) -> dict[str, set]:
    """Each node kind of the file's contribution, with the ``test`` verdicts its nodes carry."""
    found: dict[str, set] = {}
    for node in _contribution(contributions, file)["nodes"]:
        found.setdefault(node["kind"], set()).add(node["attributes"].get("test"))
    return found


def test_a_declared_python_files_decides_which_files_are_test_code(project: Any, scan_collect: Any) -> None:
    """Under ``check_*.py``: ``checks/check_foo.py`` is a test with test cases; ``pkg/test_x.py`` is not."""
    files = {
        "pytest.ini": "[pytest]\npython_files = check_*.py\n",
        "checks/check_foo.py": CHECK_TEST,
        "pkg/test_x.py": CHECK_TEST,
        "tests/helpers.py": HELPER,
        "pkg/mod.py": HELPER,
    }
    contributions = _scan(project, scan_collect, files)
    check = _kinds(contributions, "checks/check_foo.py")
    assert check["module"] == {True}
    assert check["test_case"] == {True}
    stray = _kinds(contributions, "pkg/test_x.py")
    assert set(stray) == {"module", "function"}
    assert stray["module"] == stray["function"] == {False}
    # A test directory holds test support whatever its files are named.
    assert _kinds(contributions, "tests/helpers.py")["module"] == {True}
    assert _kinds(contributions, "pkg/mod.py")["module"] == {False}


def test_without_python_files_no_file_carries_a_verdict(project: Any, scan_collect: Any) -> None:
    """With no ``python_files`` declared the core's path rule decides, as before: no node says."""
    files = {"pytest.ini": "[pytest]\npythonpath = .\n", "pkg/test_x.py": CHECK_TEST, "pkg/mod.py": HELPER}
    contributions = _scan(project, scan_collect, files)
    assert _kinds(contributions, "pkg/test_x.py")["test_case"] == {None}
    assert _kinds(contributions, "pkg/test_x.py")["module"] == {None}
    assert _kinds(contributions, "pkg/mod.py")["module"] == {None}


def test_a_conftest_binds_no_fixture_even_when_python_files_matches_it(project: Any, scan_collect: Any) -> None:
    """Under ``*.py`` a conftest is collected, but like its conftest path, its fixtures bind no module."""
    conftest = FIXTURE_CONFTEST + "\n\ndef test_inside(tool):\n    assert tool.run() == 1\n"
    files = {
        "pytest.ini": "[pytest]\npython_files = *.py\n",
        "tests/conftest.py": conftest,
        "bin/tool.py": "def run():\n    return 1\n",
        "tests/check_foo.py": FIXTURE_TEST,
    }
    contributions = _scan(project, scan_collect, files)
    assert "py:function:bin.tool.run" in _targets(contributions, "tests/check_foo.py")
    assert "py:function:bin.tool.run" not in _targets(contributions, "tests/conftest.py")
