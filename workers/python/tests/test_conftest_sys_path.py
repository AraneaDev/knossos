"""A ``conftest.py``'s ``sys.path`` edit reaches the test modules below it.

pytest imports every ``conftest.py`` from the root down to a test module's
directory before it imports the test module, so a directory a conftest puts
on ``sys.path`` is importable from the tests it governs, and from nothing
else as far as this index can tell.
"""

from __future__ import annotations

from pathlib import Path, PurePosixPath
from types import ModuleType
from typing import Any

from test_test_doubles import doubles

CONFTEST = "import sys\nfrom pathlib import Path\n\nsys.path.insert(0, str(Path(__file__).parent / 'helpers'))\n"
HELPER = "def help_out():\n    return 1\n"
TEST = "import helper_mod\n\n\ndef test_x():\n    assert helper_mod.help_out() == 1\n"


def _imports(contributions: list[dict], file: str) -> set[str]:
    [contribution] = [item for item in contributions if item["owner_key"] == f"knossos.python:file:{file}"]
    return {edge["target"] for edge in contribution["edges"] if edge["kind"] == "imports"}


def _contribution(contributions: list[dict], file: str) -> dict:
    [contribution] = [item for item in contributions if item["owner_key"] == f"knossos.python:file:{file}"]
    return contribution


def _scan(project: Any, scan_collect: Any, files: dict[str, str]) -> tuple[Path, list[dict]]:
    root = project(files)
    return root, scan_collect(root, sorted(files))


def test_a_conftest_sys_path_entry_resolves_a_test_modules_import(project: Any, scan_collect: Any) -> None:
    """``tests/unit/test_x.py``'s ``import helper_mod`` finds ``tests/helpers/helper_mod.py``."""
    root, contributions = _scan(
        project,
        scan_collect,
        {"tests/conftest.py": CONFTEST, "tests/helpers/helper_mod.py": HELPER, "tests/unit/test_x.py": TEST},
    )
    assert "py:module:tests.helpers.helper_mod" in _imports(contributions, "tests/unit/test_x.py")
    calls = {edge["target"] for edge in _contribution(contributions, "tests/unit/test_x.py")["edges"]}
    assert "py:function:tests.helpers.helper_mod.help_out" in calls
    # The conftest decided the import, so its bytes are a read of the test module.
    assert _contribution(contributions, "tests/unit/test_x.py")["reads"]["tests/conftest.py"] is not None
    assert (root / "tests/conftest.py").is_file()


def test_a_double_of_a_conftest_path_module_names_the_project_module(project: Any, scan_collect: Any) -> None:
    """``patch.object(helper_mod, "ghost")`` is judged against ``tests/helpers/helper_mod.py``."""
    test = (
        "from unittest.mock import patch\n"
        "import helper_mod\n\n\n"
        "def test_x():\n"
        "    with patch.object(helper_mod, 'ghost'):\n"
        "        pass\n"
    )
    files = {"tests/conftest.py": CONFTEST, "tests/helpers/helper_mod.py": HELPER, "tests/unit/test_x.py": test}
    found = doubles(_scan(project, scan_collect, files)[1], "tests/unit/test_x.py")
    attributes, edge = found["6:10"]
    assert edge == "py:module:tests.helpers.helper_mod"
    assert attributes["target"]["member"] == "ghost"


def test_the_root_conftest_reaches_every_test_module(project: Any, scan_collect: Any) -> None:
    """A conftest at the root governs every test below it."""
    conftest = "import os, sys\nsys.path.append(os.path.join(os.path.dirname(__file__), 'support'))\n"
    files = {"conftest.py": conftest, "support/helper_mod.py": HELPER, "tests/deep/test_x.py": TEST}
    _, contributions = _scan(project, scan_collect, files)
    assert "py:module:support.helper_mod" in _imports(contributions, "tests/deep/test_x.py")


def test_a_conftest_in_a_sibling_directory_does_not_reach(project: Any, scan_collect: Any) -> None:
    """``a/conftest.py`` governs ``a/``; ``b/test_y.py`` is not below it."""
    conftest = "import sys\nfrom pathlib import Path\nsys.path.insert(0, str(Path(__file__).parent / 'helpers'))\n"
    files = {"a/conftest.py": conftest, "a/helpers/helper_mod.py": HELPER, "b/test_y.py": TEST}
    _, contributions = _scan(project, scan_collect, files)
    assert _imports(contributions, "b/test_y.py") == {"py:module:helper_mod"}


def test_a_non_test_module_below_the_conftest_is_not_reached(project: Any, scan_collect: Any) -> None:
    """Only a module pytest collects is governed: ``tests/unit/util.py`` keeps an unresolved import."""
    files = {"tests/conftest.py": CONFTEST, "tests/helpers/helper_mod.py": HELPER, "tests/unit/util.py": TEST}
    _, contributions = _scan(project, scan_collect, files)
    assert _imports(contributions, "tests/unit/util.py") == {"py:module:helper_mod"}


def test_a_cwd_relative_entry_and_an_undeclared_directory_stay_unresolved(project: Any, scan_collect: Any) -> None:
    """``sys.path.insert(0, "helpers")`` depends on pytest's cwd; ``other/`` is on no path at all."""
    conftest = "import sys\nsys.path.insert(0, 'helpers')\n"
    test = "import helper_mod\nimport other_mod\n\n\ndef test_x():\n    pass\n"
    files = {
        "tests/conftest.py": conftest,
        "tests/helpers/helper_mod.py": HELPER,
        "helpers/helper_mod.py": HELPER,
        "other/other_mod.py": HELPER,
        "tests/unit/test_x.py": test,
    }
    _, contributions = _scan(project, scan_collect, files)
    assert _imports(contributions, "tests/unit/test_x.py") == {"py:module:helper_mod", "py:module:other_mod"}


def test_the_module_ids_elsewhere_do_not_move(worker: ModuleType, project: Any) -> None:
    """The conftest's directory is resolution only: no source root, so ``helper_mod``'s id keeps its path."""
    root = project({"tests/conftest.py": CONFTEST, "tests/helpers/helper_mod.py": HELPER, "tests/unit/test_x.py": TEST})
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.layout.prefixes == [()]
    assert index.layout.module_for("tests/helpers/helper_mod.py") == "tests.helpers.helper_mod"
    assert index.conftests.path_directories("tests/unit/test_x.py") == [PurePosixPath("tests/helpers")]
    assert index.conftests.path_directories("tests/unit/util.py") == []
