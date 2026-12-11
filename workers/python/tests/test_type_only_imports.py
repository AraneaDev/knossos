"""A type-only import finds a stub module the type checker's own search path names.

``config/sbin/pp-compose`` is a script; a wrapper runs mypy over it with
``MYPYPATH=config/typing``, set in a shell script Knossos cannot read. Its
``if TYPE_CHECKING: from _pp_compose_types import PolicyLib`` names no source
root, sibling or ``sys.path`` edit, so the import read as an external module
and ``config/typing/_pp_compose_types.py`` looked like dead code.
"""

from __future__ import annotations

from pathlib import Path
from types import ModuleType

_SCRIPT = (
    "#!/usr/bin/env python3\n"
    "from typing import TYPE_CHECKING\n"
    "if TYPE_CHECKING:\n"
    "    from _pp_compose_types import PolicyLib\n"
    "def run(lib: 'PolicyLib') -> None:\n"
    "    lib.check()\n"
)
_TYPES = "class PolicyLib:\n    def check(self) -> None: ...\n"


def _scan(worker: ModuleType, root: Path, files: list[str], source_files: list[str]) -> list[dict]:
    emitted: list[dict] = []
    worker.scan(
        {
            "root": str(root),
            "files": files,
            "source_files": source_files,
            "limits": {"max_files": 100000, "max_file_bytes": 2000000},
        },
        emitted.append,
    )
    return emitted


def _imports(contributions: list[dict]) -> list[tuple[str, str, str]]:
    return sorted(
        (edge["target"], edge["confidence"], str(edge["attributes"].get("type_only")))
        for item in contributions
        for edge in item["edges"]
        if edge["kind"] == "imports"
    )


def test_a_type_only_import_finds_the_one_project_module_of_that_name(
    worker: ModuleType, project, tmp_path: Path
) -> None:
    root = project({"config/sbin/pp-compose": _SCRIPT, "config/typing/_pp_compose_types.py": _TYPES})
    files = ["config/sbin/pp-compose", "config/typing/_pp_compose_types.py"]
    contributions = _scan(worker, root, ["config/sbin/pp-compose"], files)
    assert ("py:module:config.typing._pp_compose_types", "possible", "True") in _imports(contributions)
    references = {edge["target"] for item in contributions for edge in item["edges"]}
    assert "py:method:config.typing._pp_compose_types.PolicyLib::check" in references


def test_a_runtime_import_is_not_resolved_by_name_alone(worker: ModuleType, project) -> None:
    root = project(
        {
            "config/sbin/tool.py": "from _pp_compose_types import PolicyLib\n",
            "config/typing/_pp_compose_types.py": _TYPES,
        }
    )
    files = ["config/sbin/tool.py", "config/typing/_pp_compose_types.py"]
    targets = [target for target, _, _ in _imports(_scan(worker, root, ["config/sbin/tool.py"], files))]
    assert targets == ["py:module:_pp_compose_types"]


def test_two_modules_of_that_name_resolve_neither(worker: ModuleType, project) -> None:
    root = project(
        {
            "config/sbin/pp-compose": _SCRIPT,
            "config/typing/_pp_compose_types.py": _TYPES,
            "other/_pp_compose_types.py": _TYPES,
        }
    )
    files = ["config/sbin/pp-compose", "config/typing/_pp_compose_types.py", "other/_pp_compose_types.py"]
    targets = [target for target, _, _ in _imports(_scan(worker, root, ["config/sbin/pp-compose"], files))]
    assert "py:module:_pp_compose_types" in targets


def test_a_module_inside_a_package_is_not_a_stub_directory_candidate(worker: ModuleType, project) -> None:
    root = project(
        {
            "config/sbin/pp-compose": _SCRIPT,
            "app/__init__.py": "",
            "app/_pp_compose_types.py": _TYPES,
        }
    )
    files = ["config/sbin/pp-compose", "app/__init__.py", "app/_pp_compose_types.py"]
    targets = [target for target, _, _ in _imports(_scan(worker, root, ["config/sbin/pp-compose"], files))]
    assert "py:module:_pp_compose_types" in targets
