"""Import statements: the modules one file imports, the names they bind, and where a bare import finds its module."""

from __future__ import annotations

import ast
from pathlib import PurePosixPath
from typing import TYPE_CHECKING, Any

from .accumulator import PythonFactAccumulator
from .ast_helpers import absolute_import, ref
from .module_index import ProjectModuleIndex
from .sys_paths import sys_path_directories

if TYPE_CHECKING:
    from .collector import PythonAstFactCollector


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
        # The spellings a type-only import found by its name alone (see script_import), so only `possible`.
        self.guessed: set[str] = set()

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
        # Then what the conftests over a test module put on the path, which
        # pytest imports before it.
        found = self.index.conftests.module(self.relative, module)
        if found is None and self.collector.type_checking_depth:
            # Only a type checker runs this import, on a search path set where it cannot be read.
            found = self.index.layout.type_only_module(module)
            if found is not None:
                self.guessed.add(found)
        return module if found is None else found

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
        """An import's attributes, marked type-only when only a type checker runs it.

        And marked deferred when it sits in a function or method body: it runs
        when that is called, not when the module loads, so it closes no
        import-time cycle. A project breaks a cycle that way on purpose.
        """
        if self.collector.type_checking_depth:
            attributes = {**attributes, "type_only": True}
        if self.collector.local_function_scopes:
            attributes = {**attributes, "deferred": True}
        return attributes

    def is_own_package(self, module: str) -> bool:
        """Whether ``module`` is this file's own package or one above it, loaded before this file is."""
        return module == self.module if self.is_package else self.module.startswith(f"{module}.")

    def confidence(self, spelled: str) -> str:
        """``possible`` for an import found by its module's name alone (:meth:`script_import`), else ``certain``."""
        return "possible" if spelled in self.guessed else "certain"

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
                "imports",
                self.module_id,
                target,
                node,
                self.import_attributes({"alias": alias.asname}),
                confidence=self.confidence(spelled),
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
        attributes = self.import_attributes({"relative_level": node.level})
        submodules: list[str] = []
        for alias in node.names:
            if alias.name == "*":
                continue
            target = self.index.module_declarations(spelled).get(alias.name)
            if target is None and self.index.layout.module_file(f"{spelled}.{alias.name}") is not None:
                # `from .tools import cors` names the submodule `tools/cors.py`
                # when the package declares no `cors` of its own.
                target = ref("module", self.index.layout.canonical_module(f"{spelled}.{alias.name}"))
                submodules.append(target)
            self.aliases[alias.asname or alias.name] = target or ref("external_symbol", f"{module}.{alias.name}")
        # `from . import sibling` in a submodule loads the sibling alone: the
        # package is the importer's own, its `__init__` already loaded, so an
        # edge to it would be no dependency, and would join every such pair
        # through the package. From outside the package, or for a name the
        # package declares, the package's `__init__` is what runs.
        if len(submodules) != len(node.names) or not self.is_own_package(spelled):
            self.facts.add_edge(
                "imports", self.module_id, ref("module", module), node, attributes, confidence=self.confidence(spelled)
            )
        for target in submodules:
            self.facts.add_edge("imports", self.module_id, target, node, attributes)

    def bind_fixture_modules(self, node: ast.FunctionDef | ast.AsyncFunctionDef) -> None:
        """Bind each parameter of a test function that takes a path-loading fixture to the module it loads.

        Only in a module pytest collects (its ``python_files``,
        :meth:`ModuleLayout.is_test_module`): there a parameter named after a
        fixture is that fixture's value, and a fixture that loads a file by
        path hands over that file's module
        (:meth:`ConftestIndex.path_loaded_fixtures`). Not in a
        ``conftest.py``, even one ``python_files`` matches: pytest imports it
        as a conftest before collecting anything, and it gets no conftest
        path either (:meth:`ConftestIndex.path_directories`), so the two
        agree on what a conftest is.
        """
        if PurePosixPath(self.relative).name == "conftest.py" or not self.index.layout.is_test_module(self.relative):
            return
        if self.fixture_modules is None:
            self.fixture_modules = self.index.conftests.path_loaded_fixtures(self.relative)
        arguments = node.args
        for argument in [*arguments.posonlyargs, *arguments.args, *arguments.kwonlyargs]:
            module = self.fixture_modules.get(argument.arg)
            if module is not None:
                self.aliases[argument.arg] = ref("module", module)
