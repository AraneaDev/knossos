"""The directories a file's ``sys.path`` edits add, as project paths computed from ``__file__``."""

import ast
from pathlib import PurePosixPath

from .ast_helpers import dotted


def sys_path_directories(tree: ast.Module, relative: str) -> list[PurePosixPath]:
    """The project directories ``tree``'s ``sys.path.insert(i, d)`` and ``sys.path.append(d)`` calls add, in order.

    Only a directory the call spells from ``__file__`` counts, through
    ``Path(__file__)``, ``.resolve()``, ``.parent``, ``.parents[n]`` and ``/``,
    or ``os.path.dirname``, ``abspath``, ``realpath`` and ``join``, wrapped in
    ``str()`` or ``os.fspath()`` or not: that is a directory of the project
    relative to the file. One that climbs out of the project names none.
    """
    found: list[PurePosixPath] = []
    for node in ast.walk(tree):
        if not isinstance(node, ast.Call) or not isinstance(node.func, ast.Attribute):
            continue
        if dotted(node.func.value) != "sys.path" or node.func.attr not in ("insert", "append"):
            continue
        argument = node.args[-1] if node.args else None
        directory = file_relative_path(argument, relative) if argument is not None else None
        if directory is not None and directory not in found:
            found.append(directory)
    return found


def file_relative_path(node: ast.AST, relative: str) -> PurePosixPath | None:
    """The project path ``node`` computes from ``__file__``, see :func:`sys_path_directories`."""
    parts = file_relative_parts(node, list(PurePosixPath(relative).parts))
    return PurePosixPath(*parts) if parts is not None else None


def file_relative_parts(node: ast.AST, file: list[str]) -> list[str] | None:
    """The path segments ``node`` evaluates to below the project root, or None."""
    if isinstance(node, ast.Name) and node.id == "__file__":
        return list(file)
    if isinstance(node, ast.Call):
        name = dotted(node.func)
        if (
            name in ("Path", "pathlib.Path", "str", "os.fspath", "os.path.abspath", "os.path.realpath")
            and len(node.args) == 1
        ):
            return file_relative_parts(node.args[0], file)
        if name == "os.path.dirname" and len(node.args) == 1:
            inner = file_relative_parts(node.args[0], file)
            return inner[:-1] if inner else None
        if name == "os.path.join" and node.args:
            base = file_relative_parts(node.args[0], file)
            rest = [arg.value for arg in node.args[1:] if isinstance(arg, ast.Constant) and isinstance(arg.value, str)]
            if base is None or len(rest) != len(node.args) - 1:
                return None
            return joined(base, rest)
        if isinstance(node.func, ast.Attribute) and node.func.attr in ("resolve", "absolute") and not node.args:
            return file_relative_parts(node.func.value, file)
        return None
    if isinstance(node, ast.Attribute) and node.attr == "parent":
        inner = file_relative_parts(node.value, file)
        return inner[:-1] if inner else None
    if (
        isinstance(node, ast.Subscript)
        and isinstance(node.value, ast.Attribute)
        and node.value.attr == "parents"
        and isinstance(node.slice, ast.Constant)
        and isinstance(node.slice.value, int)
    ):
        inner = file_relative_parts(node.value.value, file)
        levels = node.slice.value + 1
        return inner[:-levels] if inner is not None and 0 < levels <= len(inner) else None
    if isinstance(node, ast.BinOp) and isinstance(node.op, ast.Div):
        base = file_relative_parts(node.left, file)
        if base is None or not isinstance(node.right, ast.Constant) or not isinstance(node.right.value, str):
            return None
        return joined(base, [node.right.value])
    return None


def joined(base: list[str], rest: list[str]) -> list[str] | None:
    """``base`` with the segments of ``rest`` appended, or None when that leaves the project.

    An absolute piece replaces everything before it, as ``/`` and
    ``os.path.join`` do, so it names a directory outside the project: None.
    """
    parts = list(base)
    for piece in rest:
        if PurePosixPath(piece).is_absolute():
            return None
        for segment in PurePosixPath(piece).parts:
            if segment == "..":
                if not parts:
                    return None
                parts.pop()
            elif segment != ".":
                parts.append(segment)
    return parts
