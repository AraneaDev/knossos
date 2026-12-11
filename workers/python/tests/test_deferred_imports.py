"""Whether an import runs when its module loads, and what ``from . import sibling`` names."""

from __future__ import annotations

from typing import Any


def import_edges(contributions: list[dict]) -> dict[tuple[str, str], dict[str, Any]]:
    return {
        (edge["source"], edge["target"]): edge.get("attributes", {})
        for contribution in contributions
        for edge in contribution["edges"]
        if edge["kind"] == "imports"
    }


def test_an_import_inside_a_function_is_deferred_and_a_module_level_one_is_not(project: Any, scan_collect: Any) -> None:
    # A function-scoped import runs when the function is called, not when the
    # module loads, so it cannot close an import-time cycle.
    source = (
        "import app.eager\n"
        "\n"
        "def build():\n"
        "    import app.lazy\n"
        "    from app import later\n"
        "    return app.lazy, later\n"
        "\n"
        "class Holder:\n"
        "    async def load(self):\n"
        "        from app.method_lazy import thing\n"
        "        return thing\n"
    )
    root = project(
        {
            "app/__init__.py": "",
            "app/eager.py": "",
            "app/lazy.py": "",
            "app/later.py": "",
            "app/method_lazy.py": "thing = 1\n",
            "app/main.py": source,
        }
    )
    edges = import_edges(scan_collect(root, ["app/main.py"]))

    assert "deferred" not in edges[("py:module:app.main", "py:module:app.eager")]
    assert edges[("py:module:app.main", "py:module:app.lazy")]["deferred"] is True
    assert edges[("py:module:app.main", "py:module:app.later")]["deferred"] is True
    assert edges[("py:module:app.main", "py:module:app.method_lazy")]["deferred"] is True


def test_from_dot_import_sibling_names_the_sibling_not_the_package(project: Any, scan_collect: Any) -> None:
    # `from . import prune_ops` in a submodule loads the sibling. The package's
    # `__init__` is already loaded by then, since it is the importer's own
    # package, so an edge to it is no dependency of the importer.
    root = project(
        {
            "pkg/__init__.py": "from .client import Client\n",
            "pkg/client.py": "from . import prune_ops\n\nclass Client:\n    pass\n",
            "pkg/prune_ops.py": "def prune():\n    return 1\n",
        }
    )
    edges = import_edges(scan_collect(root, ["pkg/__init__.py", "pkg/client.py", "pkg/prune_ops.py"]))

    assert ("py:module:pkg.client", "py:module:pkg.prune_ops") in edges
    assert ("py:module:pkg.client", "py:module:pkg") not in edges


def test_from_package_import_name_it_declares_keeps_the_package_edge(project: Any, scan_collect: Any) -> None:
    # A name the package itself declares is read from the package's `__init__`.
    root = project(
        {
            "pkg/__init__.py": "SHARED = 1\n",
            "pkg/client.py": "from . import SHARED\n",
            "outer.py": "from pkg import prune_ops\n",
            "pkg/prune_ops.py": "",
        }
    )
    edges = import_edges(scan_collect(root, ["pkg/__init__.py", "pkg/client.py", "outer.py", "pkg/prune_ops.py"]))

    assert ("py:module:pkg.client", "py:module:pkg") in edges
    # From outside the package, importing a submodule runs the package's `__init__` first.
    assert ("py:module:outer", "py:module:pkg") in edges
    assert ("py:module:outer", "py:module:pkg.prune_ops") in edges
