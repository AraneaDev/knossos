"""Filesystem-backed module resolution: source roots, mapping, collisions."""

from __future__ import annotations

import ast
import sys
from types import ModuleType
from typing import Any

import pytest


def test_module_name_strips_source_root_segments(worker: ModuleType) -> None:
    assert worker.module_name("app/models.py") == "app.models"
    assert worker.module_name("src/app/models.py", 1) == "app.models"
    assert worker.module_name("shop/__init__.py") == "shop"
    assert worker.module_name("main.py") == "main"
    assert worker.module_name("__init__.py") == "__root__"


def test_source_roots_include_bare_root_and_non_package_dirs(worker: ModuleType, project) -> None:
    root = project(
        {
            "src/app/__init__.py": "",
            "src/app/models.py": "class User: ...\n",
            "pkg/__init__.py": "",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    # `src` has no __init__.py -> source root; `pkg` is a package -> not a root.
    assert () in index.layout.prefixes
    assert ("src",) in index.layout.prefixes
    assert ("pkg",) not in index.layout.prefixes


def test_source_roots_exclude_the_knossos_namespace(worker: ModuleType, project) -> None:
    # Only the exact ".knossos" segment was excluded, so a CI checkout of the
    # analyzer parked beside the project under the same naming convention became
    # a source root and renamed the project's own modules.
    root = project(
        {
            "src/app/__init__.py": "",
            ".knossos-src/workers/python/bin/worker.py": "",
            ".knossos-ci/scratch/thing.py": "",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert ("src",) in index.layout.prefixes
    assert (".knossos-src",) not in index.layout.prefixes
    assert (".knossos-ci",) not in index.layout.prefixes


def test_module_for_prefers_deepest_source_root(worker: ModuleType, project) -> None:
    root = project(
        {
            "src/app/__init__.py": "",
            "src/app/models.py": "class User: ...\n",
            "pkg/__init__.py": "",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    # src-layout: the `src` prefix wins over the bare root.
    assert index.layout.module_for("src/app/models.py") == "app.models"
    # Top-level package keeps its full dotted path.
    assert index.layout.module_for("pkg/__init__.py") == "pkg"


def test_module_file_prefers_package_over_module(worker: ModuleType, project) -> None:
    root = project(
        {
            "shop/__init__.py": "",
            "shop/service.py": "class Gateway: ...\n",
            # A module `orders.py` and a package `orders/` collide on id `orders`.
            "orders.py": "x = 1\n",
            "orders/__init__.py": "y = 2\n",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.layout.module_file("shop.service") == root / "shop" / "service.py"
    # The package __init__.py is preferred over the same-named module file.
    assert index.layout.module_file("orders") == root / "orders" / "__init__.py"
    assert index.layout.module_file("does.not.exist") is None


def test_module_file_rejects_oversized_files(worker: ModuleType, project) -> None:
    root = project({"big.py": "x = 1\n" * 100})
    index = worker.ProjectModuleIndex(root, 3)
    assert index.layout.module_file("big") is None


def test_module_file_rejects_candidates_below_excluded_directories(worker: ModuleType, project) -> None:
    root = project({"site/__init__.py": "", "site/generated.py": "class Generated: ...\n"})
    index = worker.ProjectModuleIndex(root, 2_000_000)

    # The bare project-root prefix is still tried for dotted imports even
    # though discovery never enters site/. Resolution must not reintroduce it.
    assert index.layout.module_file("site.generated") is None


def test_module_declarations_are_parsed_and_memoized(worker: ModuleType, project) -> None:
    root = project(
        {
            "shop/__init__.py": "",
            "shop/service.py": "class Gateway:\n    pass\n\ndef helper():\n    pass\n\nCONST = 1\n",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    declarations = index.module_declarations("shop.service")
    assert declarations["Gateway"] == "py:class:shop.service.Gateway"
    assert declarations["helper"] == "py:function:shop.service.helper"
    assert "CONST" not in declarations  # module-level variables are not declarations
    # Memoized: the same dict object is returned on the second call.
    assert index.module_declarations("shop.service") is declarations


def test_a_module_re_exporting_nothing_is_not_searched_for_rebindings(worker: ModuleType, project, monkeypatch) -> None:
    # Finding the names a module binds again walks its whole tree, and only a
    # name it imports from a project module can be bound again, so a module
    # whose imports bring no project declaration is not walked.
    root = project(
        {
            "shop/__init__.py": "",
            "shop/plain.py": "from os import path\nimport json\n\nclass Cart:\n    pass\n",
            "shop/service.py": "from shop.plain import Cart\n\nCart = None\n",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    module_index = sys.modules["knossos_python.module_index"]
    real = module_index.rebinding_names
    walked: list[ast.Module] = []
    monkeypatch.setattr(module_index, "rebinding_names", lambda tree: walked.append(tree) or real(tree))

    assert index.module_declarations("shop.plain") == {"Cart": "py:class:shop.plain.Cart"}
    assert walked == []
    # A name imported from a project module and bound again is still not the import's.
    assert "Cart" not in index.module_declarations("shop.service")
    assert len(walked) == 1


def test_a_failed_declaration_is_not_memoised_as_empty(worker: ModuleType, project, monkeypatch) -> None:
    # The first importer's declaration step raises. Memoising the empty
    # placeholder left behind would answer the second importer with no
    # declarations at all, silently.
    root = project({"shop/__init__.py": "", "shop/service.py": "class Gateway:\n    pass\n"})
    index = worker.ProjectModuleIndex(root, 2_000_000)
    module_index = sys.modules["knossos_python.module_index"]
    real = module_index.top_level_declarations
    failures = [RecursionError("too deep")]

    def failing_once(tree: ast.Module, name: str) -> dict[str, str]:
        if failures:
            raise failures.pop()
        return real(tree, name)

    monkeypatch.setattr(module_index, "top_level_declarations", failing_once)
    with pytest.raises(RecursionError):
        index.module_declarations("shop.service")
    assert index.module_declarations("shop.service") == {"Gateway": "py:class:shop.service.Gateway"}


def test_a_declaration_step_that_fails_leaves_no_partial_memo(worker: ModuleType, project, monkeypatch) -> None:
    # The declarations are memoised before the re-exports are followed. A
    # failure there left the entry holding only the top-level names, and the
    # placeholder cleanup in module_declarations no longer recognised it.
    root = project(
        {"shop/__init__.py": "from .service import Gateway\n", "shop/service.py": "class Gateway:\n    pass\n"}
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    real = worker.ProjectModuleIndex._add_reexports
    failures = [RecursionError("too deep")]

    def failing_once(self: Any, *args: Any) -> None:
        if failures:
            raise failures.pop()
        real(self, *args)

    monkeypatch.setattr(worker.ProjectModuleIndex, "_add_reexports", failing_once)
    with pytest.raises(RecursionError):
        index.module_declarations("shop")
    assert index.module_declarations("shop") == {"Gateway": "py:class:shop.service.Gateway"}


def test_module_declarations_tolerate_broken_targets(worker: ModuleType, project) -> None:
    root = project({"broken.py": "def (:\n"})
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.module_declarations("broken") == {}


def test_collides_detects_module_and_package_pairs(worker: ModuleType, project) -> None:
    root = project(
        {
            "orders.py": "x = 1\n",
            "orders/__init__.py": "y = 2\n",
            "lone.py": "z = 3\n",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)
    assert index.collides(root / "orders.py", is_package=False) is True
    assert index.collides(root / "orders" / "__init__.py", is_package=True) is True
    assert index.collides(root / "lone.py", is_package=False) is False


def test_a_suffixless_python_script_resolves_to_its_own_file(worker: ModuleType, project) -> None:
    # Discovery admits an extensionless script on its shebang, so its symbols are
    # emitted — but the module name derived from it round-trips only to
    # `<name>.py`, which does not exist. Its own declarations were therefore
    # never found, so every name inside it went unresolved and each of its
    # functions read as unreferenced.
    root = project({"scripts/check-thing": "#!/usr/bin/env python3\ndef check() -> int:\n    return 0\n"})
    index = worker.ProjectModuleIndex(root, 2_000_000)

    assert index.layout.module_file("scripts.check-thing") == root / "scripts" / "check-thing"
    assert "check" in index.module_declarations("scripts.check-thing")


def test_a_suffixless_script_naming_another_interpreter_is_not_a_module(worker: ModuleType, project) -> None:
    # The gate is discovery's own shebang rule, so `import config` cannot bind
    # to a shell script that merely shares the name.
    root = project({"scripts/config": "#!/bin/sh\necho hi\n"})
    index = worker.ProjectModuleIndex(root, 2_000_000)

    assert index.layout.module_file("scripts.config") is None


def test_a_real_module_still_wins_over_a_suffixless_neighbour(worker: ModuleType, project) -> None:
    root = project(
        {
            "tool.py": "def run() -> int:\n    return 1\n",
            "tool": "#!/usr/bin/env python3\ndef run() -> int:\n    return 2\n",
        }
    )
    index = worker.ProjectModuleIndex(root, 2_000_000)

    assert index.layout.module_file("tool") == root / "tool.py"
