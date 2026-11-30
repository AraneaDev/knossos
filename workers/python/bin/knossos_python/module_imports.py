"""Import statements: the modules one file imports, the names they bind, and where a bare import finds its module."""

from __future__ import annotations

import ast
from pathlib import PurePosixPath
from typing import TYPE_CHECKING, Any

from .accumulator import PythonFactAccumulator
from .ast_helpers import absolute_import, dotted, ref
from .module_index import ProjectModuleIndex

if TYPE_CHECKING:
    from .collector import PythonAstFactCollector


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
    """``base`` with the segments of ``rest`` appended, or None when that leaves the project."""
    parts = list(base)
    for piece in rest:
        for segment in PurePosixPath(piece).parts:
            if segment == "..":
                if not parts:
                    return None
                parts.pop()
            elif segment not in (".", "/"):
                parts.append(segment)
    return parts


class ModuleImports:
    """Record one file's imports and bind the names they import.

    The collector shares its facts and import aliases, and says how deep
    its walk is inside ``if TYPE_CHECKING:`` bodies.
    """

    def __init__(self, collector: PythonAstFactCollector) -> None:
        self.collector = collector
        self.facts: PythonFactAccumulator = collector.facts
        self.index: ProjectModuleIndex = collector.index
        self.aliases = collector.aliases
        self.relative = collector.relative
        self.module = collector.module
        self.module_id = collector.module_id
        self.is_package = collector.is_package
        self.executable = collector.executable
        # The project directories this file's `sys.path.insert(..)` and
        # `sys.path.append(..)` calls put on the path, which its bare imports
        # can then load from.
        self.path_directories = sys_path_directories(collector.tree, collector.relative)
        # The modules the conftest fixtures over a test module load by path, read when a test function first asks.
        self.fixture_modules: dict[str, str] | None = None

    def script_import(self, module: str) -> str:
        """An absolute import, resolved in the importer's own directory when no source root has it.

        Only when that directory is on ``sys.path`` (:meth:`runs_from_own_directory`).
        """
        if self.index.layout.module_file(module) is not None:
            return module
        if self.runs_from_own_directory():
            sibling = self.index.layout.script_sibling_module(self.relative, module)
            if sibling is not None:
                return sibling
        # `sys.path.insert(0, str(Path(__file__).resolve().parents[1]))`
        # makes a module of that directory importable by its bare name.
        for directory in self.path_directories:
            found = self.index.layout.module_in_directory(directory, module)
            if found is not None:
                return found
        return module

    def runs_from_own_directory(self) -> bool:
        """Whether this file's own directory is first on ``sys.path`` when it runs.

        A script's is (``python3 tools/run.py``). So is a module's in a
        directory that is no package: pytest puts a test module's directory
        there, and a script run beside it puts it there for the modules it
        imports. Inside a package, a bare import never names a sibling.
        """
        if self.executable:
            return True
        directory = PurePosixPath(self.relative).parent
        return bool(directory.parts) and not self.index.layout.is_package_directory(directory)

    def import_attributes(self, attributes: dict[str, Any]) -> dict[str, Any]:
        """An import's attributes, marked type-only when only a type checker runs it."""
        return {**attributes, "type_only": True} if self.collector.type_checking_depth else attributes

    def record_import(self, node: ast.Import) -> None:
        """``import a.b`` and ``import a.b as m``: an edge to each module, and the name each binds."""
        for alias in node.names:
            spelled = self.script_import(alias.name)
            target = ref("module", self.index.layout.canonical_module(spelled))
            # `import a.b` binds `a`, the spelling less the segments after the
            # first; `import a.b as m` binds `m` to `a.b`.
            depth = 0 if alias.asname else alias.name.count(".")
            bound = (
                target
                if depth == 0
                else ref("module", self.index.layout.canonical_module(spelled.rsplit(".", depth)[0]))
            )
            self.aliases[alias.asname or alias.name.split(".")[0]] = bound
            self.facts.add_edge(
                "imports", self.module_id, target, node, self.import_attributes({"alias": alias.asname})
            )

    def record_import_from(self, node: ast.ImportFrom) -> None:
        """``from m import a``: an edge to the module, or to a submodule ``a`` names, and the name each binds."""
        spelled = absolute_import(self.module, node.level, node.module, self.is_package)
        if node.level == 0 and spelled:
            spelled = self.script_import(spelled)
        if not spelled:
            # A relative import that climbs past the top of the project: legal to
            # parse, unrunnable at import time, and nameable by nothing in the
            # graph. Report it rather than emitting `py:module:`, which is not a
            # symbol reference at all.
            self.facts.add_diagnostic(
                "PY_UNRESOLVED_RELATIVE_IMPORT",
                f"Relative import at level {node.level} has no parent package in module "
                f"'{self.module}'; the import edge was skipped.",
                node,
            )
            return
        # Named by the file the import finds, the id that file's own scan declares.
        module = self.index.layout.canonical_module(spelled)
        self.facts.add_edge(
            "imports",
            self.module_id,
            ref("module", module),
            node,
            self.import_attributes({"relative_level": node.level}),
        )
        for alias in node.names:
            if alias.name == "*":
                continue
            target = self.index.module_declarations(spelled).get(alias.name)
            if target is None and self.index.layout.module_file(f"{spelled}.{alias.name}") is not None:
                # `from .tools import cors` names the submodule `tools/cors.py`
                # when the package declares no `cors` of its own.
                target = ref("module", self.index.layout.canonical_module(f"{spelled}.{alias.name}"))
                self.facts.add_edge(
                    "imports", self.module_id, target, node, self.import_attributes({"relative_level": node.level})
                )
            self.aliases[alias.asname or alias.name] = target or ref("external_symbol", f"{module}.{alias.name}")

    def bind_fixture_modules(self, node: ast.FunctionDef | ast.AsyncFunctionDef) -> None:
        """Bind each parameter of a test function that takes a path-loading fixture to the module it loads.

        Only in a module pytest collects (``test_*.py``, ``*_test.py``):
        there a parameter named after a fixture is that fixture's value, and
        a fixture that loads a file by path hands over that file's module
        (:meth:`ProjectModuleIndex.path_loaded_fixtures`).
        """
        stem = PurePosixPath(self.relative).stem
        if not (stem.startswith("test_") or stem.endswith("_test")):
            return
        if self.fixture_modules is None:
            self.fixture_modules = self.index.path_loaded_fixtures(self.relative)
        arguments = node.args
        for argument in [*arguments.posonlyargs, *arguments.args, *arguments.kwonlyargs]:
            module = self.fixture_modules.get(argument.arg)
            if module is not None:
                self.aliases[argument.arg] = ref("module", module)
