"""A string naming a declaration of its own module is a weak reference to it.

A table of collector names resolved with ``globals()[name]`` or
``getattr(self, name)`` never names the function as a value, so without
these edges every collector reached that way read as unreferenced.
"""

from __future__ import annotations

from typing import Any

SOURCE = '''\
"""Module docstring."""


def _journald_size():
    return 1


def _du_size(path):
    return 2


def _unrelated():
    return 3


CATEGORIES = (
    ("journald", "systemd journal", "_journald_size", ()),
    ("apt", "Apt cache", "_du_size", ("/var/cache/apt",)),
    ("label", "not a name: _unrelated()", "x", ()),
)


def build(name, args):
    return globals()[name](*args)


class Reporter:
    TABLE = ("_render_rows", "missing_method")

    def report(self, name):
        return getattr(self, name)()

    def _render_rows(self):
        return []

    def _render_header(self):
        return []


DISPATCH = {"header": "_render_header"}
'''


def name_string_edges(project, scan_collect) -> list[dict[str, Any]]:
    files = {"src/app/__init__.py": "", "src/app/disk.py": SOURCE}
    root = project(files)
    [contribution] = [item for item in scan_collect(root, sorted(files)) if item["owner_key"].endswith("disk.py")]
    return [edge for edge in contribution["edges"] if edge["kind"] == "references"]


def targets(edges: list[dict[str, Any]]) -> dict[str, str]:
    return {edge["target"].split(":", 2)[-1]: edge["confidence"] for edge in edges}


def test_a_string_naming_a_module_function_is_a_possible_reference(project, scan_collect) -> None:
    found = targets(name_string_edges(project, scan_collect))

    assert found["app.disk._journald_size"] == "possible"
    assert found["app.disk._du_size"] == "possible"


def test_a_string_naming_a_method_of_the_class_is_a_possible_reference(project, scan_collect) -> None:
    found = targets(name_string_edges(project, scan_collect))

    assert found["app.disk.Reporter::_render_rows"] == "possible"


def test_a_module_level_string_naming_a_method_of_a_class_in_the_module_is_a_possible_reference(
    project, scan_collect
) -> None:
    found = targets(name_string_edges(project, scan_collect))

    assert found["app.disk.Reporter::_render_header"] == "possible"


def test_only_an_exact_identifier_string_counts(project, scan_collect) -> None:
    found = targets(name_string_edges(project, scan_collect))

    assert "app.disk._unrelated" not in found
    assert not [name for name in found if name.endswith("missing_method")]
