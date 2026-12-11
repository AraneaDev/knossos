"""pytest's ``pythonpath`` from every config file pytest reads at the root, first match winning.

pytest looks at ``pytest.toml``, ``.pytest.toml``, ``pytest.ini``,
``.pytest.ini``, ``pyproject.toml``, ``tox.ini`` and ``setup.cfg``, in that
order, and the first one that holds a pytest section is its configuration.
Each ``pythonpath`` directory is a source root, as the pyproject's is.
"""

from __future__ import annotations

from pathlib import Path
from types import ModuleType
from typing import Any

import pytest
from conftest import NO_ROOT_CONFIG
from test_test_doubles import doubles

MODULE = {"src2/pkg/__init__.py": "", "src2/pkg/mod.py": "def f():\n    return 1\n"}


def _layout(worker: ModuleType, root: Path) -> Any:
    return worker.ProjectModuleIndex(root, 2_000_000).layout


@pytest.mark.parametrize(
    ("name", "body"),
    [
        ("pytest.ini", "[pytest]\npythonpath = src2\n"),
        (".pytest.ini", "[pytest]\npythonpath = src2\n"),
        ("tox.ini", "[tox]\nenvlist = py311\n\n[pytest]\npythonpath =\n    src2\n"),
        ("setup.cfg", "[metadata]\nname = x\n\n[tool:pytest]\npythonpath = src2\n"),
        ("pytest.toml", '[pytest]\npythonpath = ["src2"]\n'),
        (".pytest.toml", '[pytest]\npythonpath = ["src2"]\n'),
        ("pyproject.toml", '[tool.pytest]\npythonpath = ["src2"]\n'),
    ],
)
def test_each_pytest_config_file_declares_its_pythonpath(
    worker: ModuleType, project: Any, name: str, body: str
) -> None:
    """``src2/pkg/mod.py`` is ``pkg.mod`` under any config file's ``pythonpath = src2``."""
    root = project({name: body, **MODULE})
    layout = _layout(worker, root)
    assert layout.prefixes == [(), ("src2",)]
    assert layout.module_for("src2/pkg/mod.py") == "pkg.mod"
    assert layout.module_file("pkg.mod") == root / "src2" / "pkg" / "mod.py"


def test_a_patch_under_an_ini_pythonpath_resolves(project: Any, scan_collect: Any) -> None:
    """``patch("pkg.mod.f")`` names the project function when ``tox.ini`` puts ``src2`` on the path."""
    test = "from unittest.mock import patch\n\n\ndef test_f():\n    with patch('pkg.mod.f'):\n        pass\n"
    root = project({"tox.ini": "[pytest]\npythonpath = src2\n", "tests/test_mod.py": test, **MODULE})
    found = doubles(scan_collect(root, [*MODULE, "tests/test_mod.py"]), "tests/test_mod.py")
    attributes, edge = found["5:10"]
    assert attributes["target"] == {"kind": "module", "specifier": "pkg.mod", "member": "f"}
    assert edge == "py:module:pkg.mod"

    # Without the declaration `pkg` is no project module: the target is outside the project.
    (root / "tox.ini").unlink()
    found = doubles(scan_collect(root, [*MODULE, "tests/test_mod.py"]), "tests/test_mod.py")
    assert found["5:10"][1] == "py:external_symbol:pkg.mod"


@pytest.mark.parametrize(
    ("files", "roots"),
    [
        # pytest.ini wins even over a pyproject that declares pytest options, and even when empty.
        (
            {
                "pytest.ini": "[pytest]\npythonpath = a\n",
                "pyproject.toml": '[tool.pytest.ini_options]\npythonpath = ["b"]\n',
            },
            [("a",)],
        ),
        ({"pytest.ini": "", "pyproject.toml": '[tool.pytest.ini_options]\npythonpath = ["b"]\n'}, []),
        ({"pytest.toml": "", "pytest.ini": "[pytest]\npythonpath = a\n"}, []),
        # A pyproject without a pytest table is passed over; one with an empty one is not.
        ({"pyproject.toml": "[tool.ruff]\nline-length = 1\n", "tox.ini": "[pytest]\npythonpath = a\n"}, [("a",)]),
        ({"pyproject.toml": "[tool.pytest.ini_options]\n", "tox.ini": "[pytest]\npythonpath = a\n"}, []),
        # A tox.ini without a [pytest] section is passed over for setup.cfg.
        ({"tox.ini": "[tox]\nenvlist = py\n", "setup.cfg": "[tool:pytest]\npythonpath = a\n"}, [("a",)]),
        ({"tox.ini": "[pytest]\n", "setup.cfg": "[tool:pytest]\npythonpath = a\n"}, []),
        # The pyproject's build-backend roots stay whatever pytest file wins.
        (
            {
                "pytest.ini": "[pytest]\npythonpath = a\n",
                "pyproject.toml": '[tool.setuptools.packages.find]\nwhere = ["b"]\n',
            },
            [("a",), ("b",)],
        ),
    ],
)
def test_the_first_pytest_config_file_wins(worker: ModuleType, project: Any, files: dict, roots: list) -> None:
    """pytest reads only the first file that holds its section, so only that file's ``pythonpath`` counts."""
    assert _layout(worker, project(files)).prefixes == [(), *roots]


@pytest.mark.parametrize(
    ("name", "body"),
    [
        # Climbing out or absolute adds nothing.
        ("pytest.ini", "[pytest]\npythonpath = ../up /abs .\n"),
        # setup.cfg's section is [tool:pytest]; pytest refuses a bare [pytest] there.
        ("setup.cfg", "[pytest]\npythonpath = src2\n"),
        # pytest's TOML mode wants a list.
        ("pytest.toml", '[pytest]\npythonpath = "src2"\n'),
        ("pyproject.toml", '[tool.pytest]\npythonpath = "src2"\n'),
        # Both pyproject styles at once is an error pytest stops on.
        ("pyproject.toml", '[tool.pytest]\npythonpath = ["src2"]\n[tool.pytest.ini_options]\npythonpath = ["src2"]\n'),
        # Unparsable files, a [DEFAULT] section and a key in another case declare nothing.
        ("pytest.ini", "[pytest]\npythonpath\n"),
        ("tox.ini", "[pytest]\npythonpath = src2\npythonpath = src2\n"),
        ("tox.ini", "[DEFAULT]\npythonpath = src2\n[pytest]\n"),
        ("tox.ini", "[pytest]\nPythonPath = src2\n"),
        ("pytest.toml", "[pytest\n"),
        ("tox.ini", "pythonpath = src2\n"),
    ],
)
def test_a_pythonpath_pytest_would_not_honour_adds_nothing(
    worker: ModuleType, project: Any, name: str, body: str
) -> None:
    """Nothing outside the root, nothing pytest refuses, and no crash."""
    root = project({name: body, **MODULE, "x/m.py": ""})
    assert _layout(worker, root).prefixes == [()]


def test_an_interpolation_string_is_text(worker: ModuleType, project: Any) -> None:
    """pytest does not interpolate, so ``%(here)s/x`` names a directory of that literal name, not ``x``."""
    body = "[pytest]\naddopts = -p no:cacheprovider %(here)s\npythonpath = %(here)s/x\n"
    layout = _layout(worker, project({"tox.ini": body, "x/m.py": ""}))
    assert layout.prefixes == [(), ("%(here)s", "x")]
    assert layout.module_for("x/m.py") == "x.m"
    assert layout.module_file("m") is None


def test_a_broken_first_file_stops_the_search(worker: ModuleType, project: Any) -> None:
    """pytest stops on a file it cannot parse, so a later file's ``pythonpath`` is not honoured either."""
    root = project({"tox.ini": "[pytest]\npythonpath\n", "setup.cfg": "[tool:pytest]\npythonpath = src2\n", **MODULE})
    assert _layout(worker, root).prefixes == [()]


def test_an_undeclared_directory_stays_unresolved(worker: ModuleType, project: Any) -> None:
    """A directory no config file names is no source root: its module keeps its path-spelled id."""
    root = project({"tox.ini": "[pytest]\npythonpath = src2\n", **MODULE, "other/pkg2/mod.py": ""})
    layout = _layout(worker, root)
    assert layout.module_for("other/pkg2/mod.py") == "other.pkg2.mod"
    assert layout.module_file("pkg2.mod") is None


def test_each_config_probe_is_recorded_until_the_first_match(worker: ModuleType, project: Any) -> None:
    """Files before the winner are recorded absent, the winner by its hash; later ones pytest does not probe."""
    root = project({"tox.ini": "[pytest]\npythonpath = src2\n", "setup.cfg": "[tool:pytest]\n", **MODULE})
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.layout.prefixes == [(), ("src2",)]
    absent = {name: None for name in list(NO_ROOT_CONFIG)[:5]}
    assert {key: index.read_hashes[key] for key in absent} == absent
    assert index.read_hashes["tox.ini"] is not None
    # setup.cfg is still read, by its hash: mypy's configuration may be there.
    assert index.read_hashes["setup.cfg"] is not None
    assert set(absent) | {"tox.ini"} <= index.shared_reads


def test_editing_a_tox_pythonpath_moves_the_environment_and_the_reads(worker: ModuleType, project: Any) -> None:
    """A new ``pythonpath`` changes the environment digest and the recorded hash of ``tox.ini``."""
    root = project({"tox.ini": "[pytest]\npythonpath = src2\n", **MODULE, "lib/m.py": ""})
    before = worker.ProjectModuleIndex(root, 2_000_000)
    environment = before.layout.environment()
    (root / "tox.ini").write_text("[pytest]\npythonpath = src2 lib\n")
    after = worker.ProjectModuleIndex(root, 2_000_000)
    assert after.layout.prefixes == [(), ("lib",), ("src2",)]
    assert after.layout.environment() != environment
    assert after.read_hashes["tox.ini"] != before.read_hashes["tox.ini"]


EXCLUDE_PYTEST_INI = {
    "segments": [],
    "prefixes": [],
    "sequences": [],
    "suffixes": [],
    "path_prefixes": ["pytest.ini"],
    "patterns": [],
}


@pytest.mark.parametrize("refusal", ["excluded", "outside the root", "over the cap"])
def test_a_first_file_present_but_unreadable_stops_the_search(
    worker: ModuleType, project: Any, tmp_path_factory: pytest.TempPathFactory, refusal: str
) -> None:
    """pytest would read that ``pytest.ini``; this index may not, so no later file's ``pythonpath`` stands in."""
    root = project({"tox.ini": "[pytest]\npythonpath = src2\n", **MODULE})
    exclusions, max_bytes = None, 2_000_000
    if refusal == "outside the root":
        outside = tmp_path_factory.mktemp("outside") / "pytest.ini"
        outside.write_text("[pytest]\n")
        (root / "pytest.ini").symlink_to(outside)
    else:
        (root / "pytest.ini").write_text("[pytest]\n" + ("# padding\n" * 50 if refusal == "over the cap" else ""))
    if refusal == "excluded":
        exclusions = worker.Exclusions(EXCLUDE_PYTEST_INI)
    if refusal == "over the cap":
        max_bytes = 100
    index = worker.ProjectModuleIndex(root, max_bytes, exclusions)
    assert index.layout.prefixes == [()]
    assert "tox.ini" not in index.read_hashes


@pytest.mark.parametrize(
    ("body", "roots"),
    [
        # pytest splits an INI ``pythonpath`` with shlex: quotes group and are dropped.
        ("[pytest]\npythonpath = \"src2\" 'lib dir'\n", [("lib dir",), ("src2",)]),
        # A quote never closed is one pytest cannot split: nothing.
        ('[pytest]\npythonpath = "src2\n', []),
    ],
)
def test_an_ini_pythonpath_is_split_as_pytest_splits_it(
    worker: ModuleType, project: Any, body: str, roots: list
) -> None:
    root = project({"tox.ini": body, **MODULE, "lib dir/m.py": ""})
    assert _layout(worker, root).prefixes == [(), *roots]


def test_a_quoted_ini_options_string_is_split_as_pytest_splits_it(worker: ModuleType, project: Any) -> None:
    root = project({"pyproject.toml": "[tool.pytest.ini_options]\npythonpath = \"'src2'\"\n", **MODULE})
    assert _layout(worker, root).prefixes == [(), ("src2",)]
