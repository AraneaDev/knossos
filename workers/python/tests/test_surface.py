"""What a file offers its importers (``surface``), and that importers name every file they learn from.

The core scans a file's readers again only when its surface changed, so each
fact an importer can take from a file without reading its bytes must move the
digest, and an edit no importer can see must leave it alone.
"""

from __future__ import annotations

from pathlib import Path
from types import ModuleType
from typing import Any

import pytest

BASE = {
    "models.py": "class Doc:\n    def save(self):\n        return 1\n\n\nclass Other:\n    pass\n",
    "repo.py": (
        "from models import Doc, Other\n\n\n"
        "class Repo:\n    held: Doc\n\n    def find(self) -> Doc:\n        return Doc()\n\n\n"
        "def load() -> Doc:\n    return Doc()\n\n\nshared = Repo()\n"
    ),
    "api.py": "from repo import load, shared\n",
    "use.py": "from api import load\n\n\ndef go():\n    return load().save()\n",
}


def _scan(worker: ModuleType, root: Path, files: dict[str, str], only: list[str] | None = None) -> dict[str, Any]:
    emitted: list[dict[str, Any]] = []
    worker.scan(
        {
            "root": str(root),
            "limits": {"max_files": 1000, "max_file_bytes": 2000000},
            "files": sorted(files) if only is None else only,
            "source_files": sorted(files),
        },
        emitted.append,
    )
    return {item["owner_key"].rsplit(":", 1)[-1]: item for item in emitted}


def _surfaces(worker: ModuleType, root: Path, files: dict[str, str]) -> dict[str, str]:
    for relative, text in files.items():
        (root / relative).write_text(text)
    return {path: item["surface"] for path, item in _scan(worker, root, files).items()}


@pytest.mark.parametrize(
    ("before", "after"),
    [
        ("return Doc()\n\n\nshared", "value = Doc()\n    return value\n\n\nshared"),
        ("from models", '"""Documented."""\nfrom models'),
        ("shared = Repo()", "shared = Repo()\ncounter = 1"),
    ],
)
def test_an_edit_no_importer_can_see_keeps_the_surface(
    worker: ModuleType, project: Any, before: str, after: str
) -> None:
    root = project(BASE)
    first = _surfaces(worker, root, BASE)
    edited = {**BASE, "repo.py": BASE["repo.py"].replace(before, after)}
    assert edited != BASE

    assert _surfaces(worker, root, edited) == first


@pytest.mark.parametrize(
    ("before", "after"),
    [
        ("def load()", "def fresh(): ...\n\n\ndef load()"),
        ("load() -> Doc", "load() -> Other"),
        ("find(self) -> Doc", "find(self) -> Other"),
        ("held: Doc", "held: Other"),
        ("    held: Doc\n", "    held: Doc\n\n    def __init__(self): ...\n"),
        ("class Repo:", "class Repo(Other):"),
        ("shared = Repo()", "shared = Doc()"),
        ("from models import Doc, Other", "from typing import Protocol\nfrom models import Doc, Other"),
    ],
)
def test_an_edit_an_importer_can_see_moves_the_surface(
    worker: ModuleType, project: Any, before: str, after: str
) -> None:
    root = project(BASE)
    first = _surfaces(worker, root, BASE)
    text = BASE["repo.py"].replace(before, after)
    if "Protocol" in after:
        text = text.replace("class Repo:", "class Repo(Protocol):")
    second = _surfaces(worker, root, {**BASE, "repo.py": text})

    assert second["repo.py"] != first["repo.py"]
    assert second["models.py"] == first["models.py"]


def test_a_class_that_moves_changes_the_surface_of_the_file_that_passes_it_on(worker: ModuleType, project: Any) -> None:
    root = project(BASE)
    first = _surfaces(worker, root, BASE)
    moved = {
        **BASE,
        "models.py": "from documents import Doc\n\n\nclass Other:\n    pass\n",
        "documents.py": "class Doc:\n    def save(self):\n        return 1\n",
    }
    second = _surfaces(worker, root, moved)

    # repo.py kept its bytes, yet what its functions return is another class.
    assert second["repo.py"] != first["repo.py"]
    # api.py passes on the same names, declared by the same file.
    assert second["api.py"] == first["api.py"]


def test_the_surface_does_not_depend_on_what_else_the_request_scans(worker: ModuleType, project: Any) -> None:
    root = project(BASE)
    together = _scan(worker, root, BASE)

    for path in BASE:
        assert _scan(worker, root, BASE, [path])[path]["surface"] == together[path]["surface"]


def test_an_importer_names_the_file_that_declares_what_it_calls(worker: ModuleType, project: Any) -> None:
    """``use.py`` names only ``api.py``, yet takes what ``load`` returns from ``repo.py``."""
    root = project(BASE)
    used = _scan(worker, root, BASE, ["use.py"])["use.py"]

    assert "repo.py" in used["reads"]
    assert "py:method:models.Doc::save" in {edge["target"] for edge in used["edges"]}


def test_an_importer_names_the_file_of_a_class_it_builds(worker: ModuleType, project: Any) -> None:
    files = {**BASE, "api.py": "from repo import Repo\n", "use.py": "from api import Repo\n\n\ndef go():\n    Repo()\n"}
    root = project(files)

    assert "repo.py" in _scan(worker, root, files, ["use.py"])["use.py"]["reads"]


def test_a_file_that_did_not_parse_has_no_surface(worker: ModuleType, project: Any) -> None:
    files = {"broken.py": "def (:\n"}

    assert "surface" not in _scan(worker, project(files), files)["broken.py"]


CYCLE = {
    "a.py": "from b import *\nfrom c import Late\n\n\nclass A:\n    def next(self) -> Late: ...\n",
    "b.py": "from c import *\n\n\nclass B:\n    pass\n",
    "c.py": "from a import *\n\n\nclass Late:\n    def back(self) -> A: ...\n\n\nshared = B()\n",
}


@pytest.mark.parametrize("first", sorted(CYCLE))
def test_modules_that_import_each_other_offer_the_same_whichever_is_read_first(
    worker: ModuleType, project: Any, first: str
) -> None:
    root = project(CYCLE)
    index = worker.ProjectModuleIndex(root, 2000000, source_files=frozenset(CYCLE))
    index.module_declarations(first.removesuffix(".py"))

    names = {"A": "py:class:a.A", "B": "py:class:b.B", "Late": "py:class:c.Late", "shared": "py:instance:b.B"}
    assert {module: index.module_declarations(module) for module in "abc"} == dict.fromkeys("abc", names)
    assert index.return_type("py:method:a.A::next") == "c.Late"
    assert index.return_type("py:method:c.Late::back") == "a.A"


def test_a_file_of_an_import_cycle_has_one_surface_whatever_the_request_scans(worker: ModuleType, project: Any) -> None:
    root = project(CYCLE)
    together = _scan(worker, root, CYCLE)

    for path in CYCLE:
        assert _scan(worker, root, CYCLE, [path])[path]["surface"] == together[path]["surface"]
