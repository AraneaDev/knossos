"""What a patch puts in place of the member it replaces, where that says the test is no stub.

A replacement that only raises (``side_effect=AssertionError(...)``, a
``def`` whose body is ``raise`` or ``pytest.fail(...)``) is a tripwire: it
proves the member is never called. One that calls the original (``wraps=``,
``mocker.spy``, a ``def`` that calls a name bound to ``owner.member``) is a
spy: the real member still runs. Either shape is ``raises`` or ``wraps``;
anything else is None.

A test that also calls another private member on the same receiver it
patches (``patch.object(manager, "_deliver")`` around ``manager._consume()``)
patches a seam inside the unit it drives; :func:`seam` names that member.
"""

from __future__ import annotations

import ast

from .factories import Arguments, is_given
from .file_index import TestFileIndex
from .frozen_names import is_dunder
from .pinned_type import raises

RAISES = "raises"
WRAPS = "wraps"


def of_keywords(arguments: Arguments, files: TestFileIndex, member: str | None) -> str | None:
    """The shape a double's own ``wraps=`` or ``side_effect=`` gives it."""
    keywords = {**arguments.keywords, **{keyword.arg: keyword.value for keyword in arguments.extra if keyword.arg}}
    if is_given(keywords.get("wraps")):
        return WRAPS
    effect = keywords.get("side_effect")
    if effect is None:
        return None
    if raises(effect):
        return RAISES
    return of_value(effect, files, member)


def of_value(value: ast.expr, files: TestFileIndex, member: str | None) -> str | None:
    """The shape of a callable put in the member's place (``new=``, ``monkeypatch.setattr``'s value)."""
    function: ast.AST | None = value if isinstance(value, ast.Lambda) else None
    if isinstance(value, ast.Name):
        binding = files.binding_of(value)
        if binding is not None and binding.kind == "def":
            function = binding.node
    if not isinstance(function, (ast.FunctionDef, ast.AsyncFunctionDef, ast.Lambda)):
        return None
    if _only_raises(function):
        return RAISES
    if member is not None and _calls_original(function, files, member):
        return WRAPS
    return None


def seam(files: TestFileIndex, call: ast.Call, receiver: ast.expr | None, member: str | None) -> str | None:
    """A private member other than ``member`` that the test calls on ``receiver`` itself, or None."""
    if receiver is None or member is None or not member.startswith("_"):
        return None
    function = files.function_of(call)
    if function is None:
        return None
    shape = ast.dump(receiver)
    for node in ast.walk(function):
        if not (isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute)):
            continue
        name = node.func.attr
        if name.startswith("_") and name != member and not is_dunder(name) and ast.dump(node.func.value) == shape:
            return name
    return None


def _only_raises(function: ast.FunctionDef | ast.AsyncFunctionDef | ast.Lambda) -> bool:
    if isinstance(function, ast.Lambda):
        return _fails(function.body)
    body = function.body
    if body and isinstance(body[0], ast.Expr) and isinstance(body[0].value, ast.Constant):
        body = body[1:]  # a docstring
    return bool(body) and all(_raises(statement) for statement in body)


def _raises(statement: ast.stmt) -> bool:
    return isinstance(statement, ast.Raise) or (isinstance(statement, ast.Expr) and _fails(statement.value))


def _fails(node: ast.expr) -> bool:
    """``pytest.fail(...)``, which raises as ``raise`` does."""
    func = node.func if isinstance(node, ast.Call) else None
    if not isinstance(func, ast.Attribute) or func.attr != "fail":
        return False
    return isinstance(func.value, ast.Name) and func.value.id == "pytest"


def _calls_original(function: ast.AST, files: TestFileIndex, member: str) -> bool:
    """Whether the callable calls a name bound to ``<owner>.<member>``: the original, saved before the patch."""
    for node in ast.walk(function):
        if not (isinstance(node, ast.Call) and isinstance(node.func, ast.Name)):
            continue
        binding = files.binding_of(node.func)
        value = None if binding is None or binding.kind != "assign" else binding.value
        if isinstance(value, ast.Attribute) and value.attr == member:
            return True
    return False
