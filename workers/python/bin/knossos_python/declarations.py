"""Declarations: the classes and functions one file declares, their members and attributes, and the names it exports."""

from __future__ import annotations

import ast
from typing import TYPE_CHECKING, Any

from .accumulator import PythonFactAccumulator
from .ast_helpers import bound_names, calls_own_super_member, dotted, is_protocol_base, ref, superseded_definitions
from .class_members import ClassMembers, assigned_self_attributes, merge_member_names, module_exports, visibility
from .fields import FieldFacts, merge_field_facts
from .foreign_writes import ForeignWrites
from .module_index import ProjectModuleIndex
from .signatures import decoration, overloaded_definitions, signature_of

if TYPE_CHECKING:
    from .collector import PythonAstFactCollector


class Declarations:
    """Declare one file's classes and functions, and walk their bodies in their scope.

    The collector shares its facts, import aliases, container and scope
    stacks, framework enrichers and receiver inference; its walk calls
    :meth:`class_definition` and :meth:`function` for each definition.
    """

    def __init__(self, collector: PythonAstFactCollector) -> None:
        self.collector = collector
        self.facts: PythonFactAccumulator = collector.facts
        self.index: ProjectModuleIndex = collector.index
        tree = collector.tree
        self.superseded = superseded_definitions(tree)
        self.overloaded = overloaded_definitions(tree)
        self.members = ClassMembers(tree, collector.resolve_name)
        self.fields = FieldFacts(tree, collector.name, collector.resolve_name, self.members, collector.index)

    def module_names(self) -> dict[str, Any]:
        """The module node's names: those it exports, and those it writes on modules and classes it imports."""
        collector: PythonAstFactCollector = self.collector
        return (
            module_exports(collector.tree, collector.is_package, self.members.dynamic)
            | ForeignWrites(collector.tree, collector.name, collector.aliases, self.index).attributes()
        )

    def class_definition(self, node: ast.ClassDef) -> None:
        """A class: its node, bases, fields and members, then its body walked as its scope."""
        collector: PythonAstFactCollector = self.collector
        canonical = f"{collector.name}.{node.name}"
        local_id = ref("class", canonical)
        decorators = collector.roles.decorators(node)
        roles = collector.roles.class_roles(node, decorators)
        self.facts.add_node(
            local_id,
            "class",
            canonical,
            node.name,
            node,
            {"decorators": decorators, "python_framework_roles": roles},
        )
        self.facts.add_edge("contains", collector.current(), local_id, node)
        bases: list[str] = []
        unseen_base = False
        for base in node.bases:
            # The `extends` edge below is what a base is; not also a reference.
            collector.called_attributes.add(id(base))
            name = dotted(base)
            target = collector.resolve_name(name, "class") if name else None
            # A base with no edge (`Base[int]`, a call, a builtin) gives names this scan cannot see.
            unseen_base = unseen_base or self.members.unseen_base(base, bool(target))
            if target:
                self.facts.add_edge("extends", local_id, target, base)
                if target.startswith("py:class:"):
                    bases.append(target.removeprefix("py:class:"))
        merge_field_facts(self.facts.nodes[local_id]["attributes"], self.fields.of(node))
        merge_member_names(self.facts.nodes[local_id]["attributes"], self.members.attributes(node, unseen_base))
        if any(is_protocol_base(base) for base in node.bases):
            collector.protocols.add(canonical)
        if any(self.is_ast_visitor_base(base) for base in node.bases):
            collector.ast_visitors.add(canonical)
        collector.class_methods[canonical] = frozenset(
            item.name for item in node.body if isinstance(item, (ast.FunctionDef, ast.AsyncFunctionDef))
        )
        collector.stored_attributes[canonical] = assigned_self_attributes(node) - collector.class_methods[canonical]
        collector.django.remember_serializer(canonical, node)
        collector.containers.append((local_id, canonical, "class"))
        collector.receivers.declare_class_attributes(canonical, node, bases)
        collector.generic_visit(node)
        collector.containers.pop()

    def function(self, node: ast.FunctionDef | ast.AsyncFunctionDef, async_function: bool) -> None:
        """A function or method: its node and attributes, then its body walked as its scope."""
        if node in self.superseded:
            # A later `def` of the same name rebinds it, so this body runs as nothing the graph can name.
            return
        collector: PythonAstFactCollector = self.collector
        if collector.containers and collector.containers[-1][2] == "class":
            parent_id, parent_canonical, _ = collector.containers[-1]
            kind, canonical = "method", f"{parent_canonical}::{node.name}"
        elif collector.containers:
            parent_id, parent_canonical, _ = collector.containers[-1]
            kind, canonical = "function", f"{parent_canonical}.<locals>.{node.name}"
        else:
            parent_id, kind, canonical = collector.current(), "function", f"{collector.name}.{node.name}"
        local_id = ref(kind, canonical)
        decorators = collector.roles.decorators(node)
        fastapi_routes = collector.fastapi.route_decorators(node)
        flask_routes = collector.flask.route_decorators(node)
        roles = collector.roles.function_roles(decorators, bool(fastapi_routes), bool(flask_routes))
        attributes: dict[str, Any]
        attributes = {"async": async_function, "decorators": decorators, "python_framework_roles": roles}
        attributes["signature"] = signature_of(node, kind == "method" and "staticmethod" not in decorators)
        attributes |= decoration(
            node, collector.resolve_name, node in self.overloaded, self.members.rebound(node, self.superseded)
        )
        attributes |= visibility(node.name) if kind == "method" else {}
        if self.registered_by_object(decorators) or (
            collector.loaded_by_path and not collector.containers and not node.name.startswith("_")
        ):
            attributes["runtime_invoked"] = True
        if kind == "method" and self.overrides_supertype_member(node, parent_canonical, decorators):
            attributes["overrides"] = True
        self.facts.add_node(local_id, kind, canonical, node.name, node, attributes)
        self.facts.add_edge("contains", parent_id, local_id, node)
        collector.fastapi.enrich_function(node, local_id, canonical, fastapi_routes)
        collector.flask.enrich_function(node, local_id, canonical, flask_routes)
        collector.containers.append((local_id, canonical, kind))
        collector.local_function_scopes.append(self.local_function_declarations(node, canonical, collector.name))
        collector.receivers.local_variable_types.append({})
        collector.receivers.parameter_types.append(collector.receivers.annotated_parameters(node))
        collector.receivers.bound_names.append(bound_names(node))
        collector.fastapi.enter_scope()
        collector.flask.enter_scope()
        restore_fastapi = collector.fastapi.register_parameters(node)
        # An import inside the function binds its names in the function only.
        # Restored in place: the framework enrichers hold this same mapping.
        outer_aliases = dict(collector.aliases)
        collector.imports.bind_fixture_modules(node)
        collector.generic_visit(node)
        collector.aliases.clear()
        collector.aliases.update(outer_aliases)
        collector.fastapi.restore_parameters(restore_fastapi)
        collector.fastapi.leave_scope()
        collector.flask.leave_scope()
        collector.receivers.parameter_types.pop()
        collector.receivers.bound_names.pop()
        collector.receivers.local_variable_types.pop()
        collector.local_function_scopes.pop()
        collector.containers.pop()

    def is_ast_visitor_base(self, base: ast.expr) -> bool:
        """Whether a base names the standard library's ``ast.NodeVisitor`` or ``ast.NodeTransformer``."""
        name = dotted(base)
        target = self.collector.resolve_name(name, "class") if name else None
        if target is None or self.index.layout.module_file("ast") is not None:
            return False
        return target.split(":", 2)[-1] in {"ast.NodeVisitor", "ast.NodeTransformer"}

    def overrides_supertype_member(
        self, node: ast.FunctionDef | ast.AsyncFunctionDef, owner: str, decorators: list[str]
    ) -> bool:
        """Whether a method fulfils a supertype's member, by the source's word or by dispatch.

        ``@override`` from ``typing`` or ``typing_extensions`` is the source
        saying so, and so is a ``super()`` call of the method's own name,
        which only works when a supertype has that member: a dependency's
        base is not scanned, so this is the one sign of an override of it.
        An AST visitor's ``visit``, ``generic_visit`` and ``visit_<Node>``
        hooks are called by ``NodeVisitor.visit`` through ``getattr``, so no
        call names them. A same-named decorator from anywhere else says
        nothing.
        """
        name = node.name
        if owner in self.collector.ast_visitors and (name in {"visit", "generic_visit"} or name.startswith("visit_")):
            return True
        if calls_own_super_member(node):
            return True
        typing_modules = {"typing", "typing_extensions"}
        imported = {f"{module}.override" for module in typing_modules}
        for decorator in decorators:
            head, _, member = decorator.rpartition(".")
            if member != "override":
                continue
            if head:
                if (self.collector.aliases.get(head) or "").removeprefix("py:module:") in typing_modules:
                    return True
            elif (self.collector.aliases.get("override") or "").split(":", 2)[-1] in imported:
                return True
        return False

    def registered_by_object(self, decorators: list[str]) -> bool:
        """Whether a decorator hands the function to an object that calls it.

        ``@tq.register("scan")`` and ``@bus.on`` register the function with a
        queue or a bus, which calls it at runtime, so no call names it. A
        decorator reached through an imported module, ``@functools.cache``,
        wraps the function without registering it anywhere.
        """
        for name in decorators:
            head, _, member = name.partition(".")
            if member and not (self.collector.aliases.get(head) or "").startswith("py:module:"):
                return True
        return False

    @staticmethod
    def local_function_declarations(
        node: ast.FunctionDef | ast.AsyncFunctionDef, parent_canonical: str, module: str
    ) -> dict[str, str]:
        declarations: dict[str, str] = {}
        pending: list[ast.AST] = list(reversed(node.body))
        while pending:
            child = pending.pop()
            if isinstance(child, (ast.FunctionDef, ast.AsyncFunctionDef)):
                canonical = f"{parent_canonical}.<locals>.{child.name}"
                declarations[child.name] = ref("function", canonical)
                continue
            if isinstance(child, ast.ClassDef):
                # A class defined in a function is named at module level.
                declarations[child.name] = ref("class", f"{module}.{child.name}")
                continue
            if isinstance(child, ast.Lambda):
                continue
            pending.extend(reversed(list(ast.iter_child_nodes(child))))
        return declarations
