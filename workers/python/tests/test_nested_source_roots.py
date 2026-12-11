"""Source roots a project declares below the repository root.

A Python project often lives in a subdirectory of the repository
(``backend/pyproject.toml``), and its code imports its packages from there:
``from core.x import Y``, not ``from backend.core.x import Y``. The directory
holding the project's configuration, when it is no package itself, is a source
root, and so is each directory that configuration declares (pytest's
``pythonpath``, setuptools, mypy's ``mypy_path``), relative to it. The bare
root stays first, so an import spelled from the repository root still resolves.
"""

from __future__ import annotations

from pathlib import Path
from types import ModuleType
from typing import Any

from test_sys_path_imports import edges

LIMITS = {"max_files": 100000, "max_file_bytes": 2000000}

# The layout of the repository this was found on: pytest runs from backend/,
# which its pyproject puts on the path, and no backend/__init__.py.
BACKEND = {
    "backend/pyproject.toml": '[project]\nname = "app"\n\n[tool.pytest.ini_options]\npythonpath = ["."]\n',
    "backend/core/__init__.py": "",
    "backend/core/x.py": "class Y:\n    pass\n",
    "backend/services/__init__.py": "",
    "backend/services/z.py": "from core.x import Y\n\n\ndef make():\n    return Y()\n",
    "frontend/tool.py": "def unrelated():\n    return 1\n",
}


def _scan(worker: ModuleType, root: Path, files: list[str]) -> list[dict]:
    emitted: list[dict] = []
    worker.scan({"root": str(root), "files": files, "limits": LIMITS, "source_files": files}, emitted.append)
    return emitted


def _layout(worker: ModuleType, root: Path, files: dict[str, str]) -> Any:
    sources = frozenset(name for name in files if name.endswith(".py"))
    return worker.ProjectModuleIndex(root, 2_000_000, None, sources).layout


def test_an_import_from_a_nested_projects_root_resolves(worker: ModuleType, project: Any) -> None:
    """``from core.x import Y`` in ``backend/services/z.py`` names ``backend/core/x.py``."""
    root = project(BACKEND)
    files = [name for name in BACKEND if name.endswith(".py")]
    contributions = _scan(worker, root, files)

    assert ("py:module:services.z", "py:module:core.x") in edges(contributions, "imports")
    assert ("py:function:services.z.make", "py:class:core.x.Y") in edges(contributions, "calls")
    modules = {node["local_id"] for contribution in contributions for node in contribution["nodes"]}
    assert "py:class:core.x.Y" in modules
    # A file outside the nested project keeps its name from the repository root.
    assert "py:function:frontend.tool.unrelated" in modules


def test_a_nested_project_directory_is_a_source_root(worker: ModuleType, project: Any) -> None:
    root = project(BACKEND)
    layout = _layout(worker, root, BACKEND)
    assert layout.prefixes == [(), ("backend",)]
    assert layout.module_for("backend/core/x.py") == "core.x"
    assert layout.module_for("frontend/tool.py") == "frontend.tool"
    # An import spelled from the repository root still finds the file, under its id.
    assert layout.canonical_module("backend.core.x") == "core.x"


def test_a_nested_project_that_is_a_package_is_no_source_root(worker: ModuleType, project: Any) -> None:
    """``pkg/__init__.py`` makes ``pkg`` a package of the root, whatever configuration it holds."""
    files = {
        "pkg/pyproject.toml": '[tool.pytest.ini_options]\npythonpath = ["."]\n',
        "pkg/__init__.py": "",
        "pkg/a.py": "def f():\n    return 1\n",
    }
    layout = _layout(worker, project(files), files)
    assert layout.prefixes == [()]
    assert layout.module_for("pkg/a.py") == "pkg.a"


def test_a_nested_projects_declared_directories_are_relative_to_it(worker: ModuleType, project: Any) -> None:
    files = {
        "libs/core/pyproject.toml": '[tool.setuptools.packages.find]\nwhere = ["src"]\n',
        "libs/core/src/corelib/__init__.py": "",
        "libs/core/src/corelib/m.py": "def f():\n    return 1\n",
        "libs/core/tests/test_m.py": "from corelib.m import f\n",
        "api/pyproject.toml": '[tool.pytest.ini_options]\npythonpath = ["app", "../shared"]\n',
        "api/app/main.py": "",
        "shared/util.py": "",
    }
    layout = _layout(worker, project(files), files)
    assert layout.prefixes == [(), ("api",), ("api", "app"), ("libs", "core"), ("libs", "core", "src"), ("shared",)]
    assert layout.module_for("libs/core/src/corelib/m.py") == "corelib.m"
    assert layout.module_for("libs/core/tests/test_m.py") == "tests.test_m"
    assert layout.module_for("api/app/main.py") == "main"
    assert layout.module_for("shared/util.py") == "util"


def test_a_nested_declaration_that_climbs_out_of_the_repository_declares_nothing(
    worker: ModuleType, project: Any
) -> None:
    files = {"a/pyproject.toml": '[tool.pytest.ini_options]\npythonpath = ["../../out"]\n', "a/m.py": ""}
    layout = _layout(worker, project(files), files)
    assert layout.prefixes == [(), ("a",)]


def test_mypy_path_declares_a_source_root(worker: ModuleType, project: Any) -> None:
    files = {
        "mypy.ini": "[mypy]\nmypy_path = $MYPY_CONFIG_FILE_DIR/lib, stubs\n",
        "lib/pkg/__init__.py": "",
        "lib/pkg/m.py": "",
    }
    layout = _layout(worker, project(files), files)
    assert layout.prefixes == [(), ("lib",), ("stubs",)]
    assert layout.module_for("lib/pkg/m.py") == "pkg.m"


def test_mypy_path_in_a_pyproject_declares_a_source_root(worker: ModuleType, project: Any) -> None:
    files = {
        "svc/pyproject.toml": '[tool.mypy]\nmypy_path = "src"\n',
        "svc/__init__.py": "",
        "svc/src/pkg/m.py": "",
    }
    layout = _layout(worker, project(files), files)
    # svc is a package, so it is no root itself, but what it declares still is.
    assert layout.prefixes == [(), ("svc", "src")]


def test_a_repository_without_nested_projects_keeps_its_names(worker: ModuleType, project: Any) -> None:
    """No configuration below the root: every id is what it was, named from the root."""
    files = {"app/models/user.py": "", "app/__init__.py": "", "scripts/run.py": "", "docs/conf.py": ""}
    layout = _layout(worker, project(files), files)
    assert layout.prefixes == [()]
    assert layout.module_for("app/models/user.py") == "app.models.user"
