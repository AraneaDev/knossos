"""Call edges: the declaration a call names, the calls it implies, and the endpoints, tasks and files it reaches."""

from __future__ import annotations

import ast
from typing import TYPE_CHECKING

from .accumulator import PythonFactAccumulator
from .ast_helpers import dotted, ref
from .launches import LaunchRecorder
from .module_index import ProjectModuleIndex
from .outbound import OutboundCallRecorder
from .receiver_types import ReceiverTypeInference

if TYPE_CHECKING:
    from .collector import PythonAstFactCollector


class CallEdges:
    """Record what each call of one file reaches.

    The collector shares its facts, import aliases, container stack and
    receiver inference, and the per-class names its walk has gathered.
    """

    def __init__(self, collector: PythonAstFactCollector) -> None:
        self.collector = collector
        self.facts: PythonFactAccumulator = collector.facts
        self.index: ProjectModuleIndex = collector.index
        self.receivers: ReceiverTypeInference = collector.receivers
        self.outbound = OutboundCallRecorder(
            collector.facts, collector.index, collector.aliases, collector.resolve_name, collector.current
        )
        self.launches = LaunchRecorder(
            collector.facts, collector.aliases, collector.current, collector.tree, collector.relative
        )

    def record(self, node: ast.Call) -> None:
        """The ``calls`` edge of one call, and what the framework enrichers read from it."""
        collector: PythonAstFactCollector = self.collector
        collector.called_attributes.add(id(node.func))
        name = dotted(node.func)
        collector.validated_field(node)
        self.launches.loaded_file(node)
        self.outbound.request_endpoint(node, name)
        target = None
        if not self.outbound.record_submission(node, name) and name:
            member = name.rsplit(".", 1)
            if len(member) == 2:
                target = self.receivers.receiver_member(member[0], member[1])
            if target is None and name.startswith("self.") and name.count(".") == 1 and collector.containers:
                # Only a direct `self.<name>()`. `self.a.b()` is a call on
                # whatever `a` holds, and reading it as a member of this class
                # invents a symbol named `a.b` that nothing declares.
                class_container = next((item for item in reversed(collector.containers) if item[2] == "class"), None)
                attribute = name.split(".", 1)[1]
                if class_container and attribute not in collector.stored_attributes.get(
                    class_container[1], frozenset()
                ):
                    target = ref("method", f"{class_container[1]}::{attribute}")
            target = target or collector.resolve_name(name, "function")
            if target is None and len(member) == 2:
                collector.untyped_calls.add(member[1])
        elif isinstance(node.func, ast.Attribute) and isinstance(node.func.value, ast.Call):
            # `Repo().count()`: the class just instantiated types the receiver,
            # and so does the class a call returns (see `returned_class`). Any
            # other call's result has no type this worker follows.
            held = self.receivers.fresh_instance_class(node.func.value)
            if held is None:
                collector.untyped_calls.add(node.func.attr)
            else:
                target = ref("method", f"{held}::{node.func.attr}")
        if (
            name == "getattr"
            and not self.receivers.shadows_builtin("getattr")
            and len(node.args) >= 2
            and isinstance(node.args[1], ast.Constant)
            and isinstance(node.args[1].value, str)
        ):
            # `getattr(editor, "narrowed")` looks a member up by name on a
            # receiver the call leaves untyped.
            collector.untyped_calls.add(node.args[1].value)
        if (
            target
            and target.startswith("py:method:")
            and collector.is_protocol(target.removeprefix("py:method:").split("::")[0])
        ):
            collector.untyped_calls.add(target.rsplit("::", 1)[1])
        # Calling an instance (`repo()`) names no declaration of its own.
        if target and not target.startswith("py:instance:"):
            self.facts.add_edge("calls", collector.current(), target, node, self.receivers.unbound(name, target))
        self.implied_calls(target, node)
        collector.fastapi.enrich_call(node, name)
        collector.flask.enrich_call(node, name)
        collector.django.enrich_call(node, name)

    def implied_calls(self, target: str | None, node: ast.Call) -> None:
        """The calls a call of ``target`` makes that no source names: a class's ``__init__``, a visitor's hooks."""
        # Calling a class runs the `__init__` it declares.
        initialiser = self.index.initialiser(target) if target and target.startswith("py:class:") else None
        if initialiser is not None:
            self.facts.add_edge("calls", self.collector.current(), initialiser, node)
        for hook in self.dispatched_hooks(target):
            self.facts.add_edge(
                "calls", self.collector.current(), hook, node, {"dispatch": "ast.NodeVisitor"}, confidence="probable"
            )

    def dispatched_hooks(self, target: str | None) -> list[str]:
        """The ``visit_<Node>`` hooks a call of an AST visitor's inherited ``visit`` reaches.

        ``ast.NodeVisitor.visit`` looks the hook up by the node's type through
        ``getattr``, so no call names one: the call may reach each hook the
        visitor declares. A visitor that declares its own ``visit`` decides
        itself what it calls.
        """
        if target is None or not target.startswith("py:method:") or not target.endswith("::visit"):
            return []
        owner = target.removeprefix("py:method:").rsplit("::", 1)[0]
        methods = self.collector.class_methods.get(owner, frozenset())
        if owner not in self.collector.ast_visitors or "visit" in methods:
            return []
        return [ref("method", f"{owner}::{name}") for name in sorted(methods) if name.startswith("visit_")]
