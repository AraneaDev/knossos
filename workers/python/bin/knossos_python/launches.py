"""Launches: the files an argv the code builds runs as a process."""

import ast
from collections.abc import Callable
from pathlib import PurePosixPath

from .accumulator import PythonFactAccumulator
from .ast_helpers import dotted, ref
from .fixtures import module_paths, path_of

# Programs that run the script named after them, by basename: an argv starting with one launches that script.
# BEGIN GENERATED worker-constants:launch_interpreters
INTERPRETERS = {"php", "node", "nodejs", "bun", "deno", "python", "python3", "ruby", "perl", "bash", "sh", "zsh"}
# END GENERATED worker-constants:launch_interpreters

# Calls that load a Python file by its path, with the position and keyword of the path argument.
PATH_LOADERS = {
    "importlib.util.spec_from_file_location": (1, "location"),
    "importlib.machinery.SourceFileLoader": (1, "path"),
    "runpy.run_path": (0, "path_name"),
}


class LaunchRecorder:
    """Record the file a built argv launches.

    The collector shares its facts and import aliases, and supplies the
    declaration the argv is built in (``current``).
    """

    def __init__(
        self,
        facts: PythonFactAccumulator,
        aliases: dict[str, str],
        current: Callable[[], str],
        tree: ast.Module | None = None,
        relative: str = "",
    ) -> None:
        self.facts = facts
        self.aliases = aliases
        self.current = current
        self.tree = tree
        self.relative = relative
        # The project paths the module-level names hold (``_SCRIPT = ROOT / "bin" / "tool"``), read on first use.
        self._paths: dict[str, PurePosixPath] | None = None

    def file_path(self, value: ast.expr) -> str | None:
        """The project path ``value`` names when it is built on ``__file__``, directly or through a module-level name.

        ``str()`` and ``os.fspath()`` around it are looked through. Only a path
        below the project root that names something inside it counts.
        """
        if self.tree is None:
            return None
        while isinstance(value, ast.Call) and dotted(value.func) in {"str", "os.fspath"} and len(value.args) == 1:
            value = value.args[0]
        if self._paths is None:
            self._paths = module_paths(self.tree, PurePosixPath(self.relative))
        path = path_of(value, PurePosixPath(self.relative), self._paths)
        return None if path is None or not path.parts or path.as_posix() == "." else path.as_posix()

    def loaded_file(self, node: ast.Call) -> None:
        """A file loaded by its path: ``spec_from_file_location(name, path)``,
        ``SourceFileLoader(name, path)`` or ``runpy.run_path(path)``.

        Running a file's code in this process reaches it as surely as launching
        it does, and nothing imports it: a test loading an extensionless script
        by path is the only edge into that script. So it is a speculative
        ``launches`` edge naming the path, which the core binds to that file's
        module, or drops when the project holds no such file. The path is one
        built on ``__file__`` (through a module-level name or not), or the
        literal parts of one joined to a root (:func:`argv_path`).
        """
        spelled = dotted(node.func) or ""
        head, _, rest = spelled.partition(".")
        alias = self.aliases.get(head, "")
        # `from runpy import run_path` binds `run_path` to `py:external_symbol:runpy.run_path`.
        imported = alias.split(":", 2)[-1] if alias.startswith(("py:external_symbol:", "py:module:")) else head
        position = PATH_LOADERS.get(f"{imported}.{rest}" if rest else imported)
        if position is None:
            return
        index, keyword = position
        value = node.args[index] if len(node.args) > index else None
        value = value or next((item.value for item in node.keywords if item.arg == keyword), None)
        if value is None:
            return
        path = self.file_path(value) or argv_path(value, program=False)
        if path is not None:
            self.facts.add_edge(
                "launches",
                self.current(),
                ref("launched_file", path),
                node,
                {"speculative": True},
                confidence="probable",
            )

    def launched_file(self, values: list[ast.expr], node: ast.AST) -> None:
        """An argv the code builds: ``[sys.executable, ..., str(ROOT / "worker.py")]`` or
        ``["node", "js/worker.js"]``, or ``[str(ROOT) + "/bin/tool", ...]``.

        Its script (the first path after an interpreter) or its program (a path joined to a
        root in first place) is a file the process runs, so a speculative ``launches`` edge
        names it by path; the core resolves the path to that file's module and drops the edge
        when the project holds no such file.
        """
        if not values:
            return
        first = values[0]
        spelled = dotted(first) or ""
        head = spelled.split(".")[0]
        interpreter = (
            isinstance(first, ast.Constant)
            and isinstance(first.value, str)
            and first.value.rsplit("/", 1)[-1] in INTERPRETERS
        ) or (spelled.endswith(".executable") and self.aliases.get(head, head) in {"sys", "py:module:sys"})
        for value in values[1:] if interpreter else values[:1]:
            named = self.file_path(value) if isinstance(_unwrapped(value), ast.Name) else None
            path = (file_like(named) if named else None) or argv_path(value, program=not interpreter)
            if path is not None:
                attributes = {"speculative": True}
                self.facts.add_edge(
                    "launches", self.current(), ref("launched_file", path), node, attributes, confidence="probable"
                )
                return


def _unwrapped(value: ast.expr) -> ast.expr:
    """``value`` less a ``str()`` or ``os.fspath()`` around it."""
    if isinstance(value, ast.Call) and dotted(value.func) in {"str", "os.fspath"} and len(value.args) == 1:
        return value.args[0]
    return value


def argv_path(value: ast.expr, program: bool) -> str | None:
    """The project-relative path an argv element names, when it reads as a path to a file.

    A string literal, or the literal parts a path is joined from: ``str(ROOT / "a" / "b.py")``,
    ``ROOT + "/bin/tool"``, ``f"{ROOT}/bin/tool"`` or ``os.path.join(ROOT, "bin", "tool")``. A
    program in first place must be joined to something, since a bare literal there is a command
    looked up on PATH; an option (``-I``, ``--flag``) is never a path, and a name with no
    directory is one only with a script's extension (``run.py``).
    """
    if isinstance(value, ast.Call) and dotted(value.func) == "str" and len(value.args) == 1:
        value = value.args[0]
    literal: str | None = None
    if isinstance(value, ast.Constant) and isinstance(value.value, str):
        literal = None if program else value.value
    elif isinstance(value, ast.BinOp) and isinstance(value.op, ast.Div):
        parts: list[str] = []
        while isinstance(value, ast.BinOp) and isinstance(value.op, ast.Div):
            if not (isinstance(value.right, ast.Constant) and isinstance(value.right.value, str)):
                break
            parts.append(value.right.value)
            value = value.left
        literal = "/".join(reversed(parts)) if parts else None
    elif isinstance(value, ast.BinOp) and isinstance(value.op, ast.Add):
        right = value.right
        literal = right.value if isinstance(right, ast.Constant) and isinstance(right.value, str) else None
    elif isinstance(value, ast.JoinedStr) and len(value.values) > 1:
        last = value.values[-1]
        literal = last.value if isinstance(last, ast.Constant) and isinstance(last.value, str) else None
    elif isinstance(value, ast.Call) and (dotted(value.func) or "").endswith("path.join"):
        tail: list[str] = []
        for argument in reversed(value.args):
            if not (isinstance(argument, ast.Constant) and isinstance(argument.value, str)):
                break
            tail.append(argument.value)
        literal = "/".join(reversed(tail)) if tail and len(tail) < len(value.args) else None
    if literal is None:
        return None
    return file_like(literal.removeprefix("./").lstrip("/"))


def file_like(path: str) -> str | None:
    """``path`` when it reads as a path to a file: an option, a bare name with no script extension, a directory
    or a word with a space, ``=`` or ``:`` in it is not."""
    script = path.endswith((".py", ".js", ".mjs", ".cjs", ".ts", ".php", ".rb", ".pl", ".sh"))
    if (
        path.startswith("-")
        or ("/" not in path and not script)
        or path.endswith("/")
        or any(c in path for c in " \t=:")
    ):
        return None
    return path
