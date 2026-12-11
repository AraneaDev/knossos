"""Strings that name a declaration of their own module, as weak references to it.

A dispatch table of names is a common way to reach a function without naming
it as a value::

    _CATEGORIES = (("journald", "systemd journal", "_journald_size", ()),)
    collector = globals()[collector_name]

Nothing calls or names ``_journald_size``, so it read as unreferenced. A
string equal to the name of a function or class the module declares, or of a
method of a class in it, is taken as a ``possible`` reference: the claim is
only that something may resolve the name at runtime.

Deliberately narrow: the whole string must be an identifier, and only this
module's own declarations count. A docstring names nothing.
"""

from __future__ import annotations

import ast
import keyword
from typing import TYPE_CHECKING

from .ast_helpers import ref

if TYPE_CHECKING:
    from .collector import PythonAstFactCollector


class NameStrings:
    """Emit a ``possible`` reference for a string naming a declaration of the module."""

    def __init__(self, collector: PythonAstFactCollector) -> None:
        self.collector = collector
        tree = collector.tree
        self.docstrings = {id(statement.value) for statement in _docstring_statements(tree)}
        # Method name -> the methods by that name across the module's classes.
        self.methods: dict[str, list[str]] = {}
        for node in ast.walk(tree):
            if isinstance(node, ast.ClassDef):
                canonical = f"{collector.name}.{node.name}"
                for item in node.body:
                    if isinstance(item, (ast.FunctionDef, ast.AsyncFunctionDef)):
                        self.methods.setdefault(item.name, []).append(ref("method", f"{canonical}::{item.name}"))

    def record(self, node: ast.Constant) -> None:
        value = node.value
        if not isinstance(value, str) or not value.isidentifier() or keyword.iskeyword(value):
            return
        if id(node) in self.docstrings:
            return
        collector = self.collector
        current = collector.current()
        for target in self.targets(value):
            if target != current:
                collector.facts.add_edge(
                    "references", current, target, node, {"name_string": True}, confidence="possible"
                )

    def targets(self, name: str) -> list[str]:
        """The declarations of this module ``name`` may stand for, where the string sits."""
        collector = self.collector
        found: list[str] = []
        declared = collector.index.module_declarations(collector.name).get(name)
        own = tuple(f"py:{kind}:{collector.name}." for kind in ("function", "class"))
        if declared is not None and declared.startswith(own):
            found.append(declared)
        enclosing = next((item for item in reversed(collector.containers) if item[2] == "class"), None)
        if enclosing is not None:
            # Inside a class, `getattr(self, name)` reaches that class's own methods.
            if name in collector.class_methods.get(enclosing[1], ()):
                found.append(ref("method", f"{enclosing[1]}::{name}"))
        else:
            found.extend(self.methods.get(name, ()))
        return found


def _docstring_statements(tree: ast.Module) -> list[ast.Expr]:
    """The docstring statements of the module and of every function and class in it."""
    found: list[ast.Expr] = []
    for node in ast.walk(tree):
        if isinstance(node, (ast.Module, ast.ClassDef, ast.FunctionDef, ast.AsyncFunctionDef)) and node.body:
            first = node.body[0]
            if isinstance(first, ast.Expr) and isinstance(first.value, ast.Constant):
                found.append(first)
    return found
