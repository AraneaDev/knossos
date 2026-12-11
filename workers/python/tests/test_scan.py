"""End-to-end behaviour of ``worker.scan`` over crafted project trees."""

from __future__ import annotations

import hashlib
from pathlib import Path
from types import ModuleType

import pytest
from conftest import patch_everywhere


def _diag_codes(contribution: dict) -> list[str]:
    return [item["code"] for item in contribution["diagnostics"]]


def _edges(contribution: dict) -> list[tuple[str, str, str]]:
    return [(edge["kind"], edge["source"], edge["target"]) for edge in contribution["edges"]]


def test_bom_prefixed_file_parses_without_syntax_error(worker: ModuleType, tmp_path: Path, scan_collect) -> None:
    # A UTF-8 BOM is legal Python; reading text as utf-8 would misreport it.
    (tmp_path / "boms.py").write_bytes(b"\xef\xbb\xbfclass Widget:\n    pass\n")
    [contribution] = scan_collect(tmp_path, ["boms.py"])
    assert _diag_codes(contribution) == []
    assert any(node["kind"] == "class" and node["display_name"] == "Widget" for node in contribution["nodes"])


def test_pep263_encoded_file_parses_without_syntax_error(worker: ModuleType, tmp_path: Path, scan_collect) -> None:
    # A PEP 263 coding cookie with a latin-1 byte would raise UnicodeDecodeError
    # under utf-8 text decoding; parsing bytes honours the declared encoding.
    (tmp_path / "latin.py").write_bytes(b"# -*- coding: latin-1 -*-\n# \xe9 accented comment\nclass Caf:\n    pass\n")
    [contribution] = scan_collect(tmp_path, ["latin.py"])
    assert _diag_codes(contribution) == []
    assert any(node["kind"] == "class" for node in contribution["nodes"])


def test_src_layout_imports_resolve_to_declared_nodes(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "src/app/__init__.py": "",
            "src/app/models.py": "class User:\n    pass\n",
            "src/app/service.py": "from app.models import User\n\n\ndef make() -> None:\n    User()\n",
        }
    )
    [contribution] = scan_collect(root, ["src/app/service.py"])
    module = next(node for node in contribution["nodes"] if node["kind"] == "module")
    # Source root `src` is stripped so the module id matches the import path.
    assert module["canonical_name"] == "app.service"
    assert ("imports", "py:module:app.service", "py:module:app.models") in _edges(contribution)
    # The reference resolves to the real declared class, not an external symbol.
    assert ("calls", "py:function:app.service.make", "py:class:app.models.User") in _edges(contribution)


def test_import_targets_are_batch_independent(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "pkg/__init__.py": "",
            "pkg/models.py": "class Account:\n    pass\n",
            "pkg/api.py": "from pkg.models import Account\n",
        }
    )
    # Whether or not models.py shares the request, the import resolves identically.
    with_target = scan_collect(root, ["pkg/api.py", "pkg/models.py"])
    without_target = scan_collect(root, ["pkg/api.py"])
    api_with = next(c for c in with_target if c["owner_key"].endswith("pkg/api.py"))
    api_without = next(c for c in without_target if c["owner_key"].endswith("pkg/api.py"))
    assert api_with["edges"] == api_without["edges"]
    assert ("imports", "py:module:pkg.api", "py:module:pkg.models") in _edges(api_without)


def test_syntax_error_isolated_to_one_file(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "good.py": "class Ok:\n    pass\n",
            "bad.py": "def (:\n",
        }
    )
    contributions = {c["owner_key"].rsplit(":", 1)[-1]: c for c in scan_collect(root, ["good.py", "bad.py"])}
    assert _diag_codes(contributions["bad.py"]) == ["PY_SYNTAX_ERROR"]
    # The healthy file still produced its facts.
    assert any(node["kind"] == "class" for node in contributions["good.py"]["nodes"])


def test_internal_error_becomes_per_file_diagnostic(monkeypatch, worker: ModuleType, project, scan_collect) -> None:
    root = project({"good.py": "x = 1\n", "boom.py": "y = 2\n"})

    real_collect = worker.PythonAstFactCollector.collect

    def flaky(self):  # type: ignore[no-untyped-def]
        if self.relative == "boom.py":
            raise RuntimeError("collector exploded")
        return real_collect(self)

    monkeypatch.setattr(worker.PythonAstFactCollector, "collect", flaky)
    contributions = {c["owner_key"].rsplit(":", 1)[-1]: c for c in scan_collect(root, ["good.py", "boom.py"])}
    assert _diag_codes(contributions["boom.py"]) == ["PY_INTERNAL_ERROR"]
    assert contributions["good.py"]["nodes"]  # unaffected by the sibling failure


def test_recursion_error_during_parse_is_isolated(monkeypatch, worker: ModuleType, project, scan_collect) -> None:
    root = project({"deep.py": "x = 1\n"})
    original = worker.ast.parse

    def exploding(*args, **kwargs):  # type: ignore[no-untyped-def]
        raise RecursionError("too deep")

    monkeypatch.setattr(worker.ast, "parse", exploding)
    try:
        [contribution] = scan_collect(root, ["deep.py"])
    finally:
        monkeypatch.setattr(worker.ast, "parse", original)
    assert _diag_codes(contribution) == ["PY_INTERNAL_ERROR"]


def test_module_collision_emits_diagnostic(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "orders.py": "class Order:\n    pass\n",
            "orders/__init__.py": "z = 1\n",
        }
    )
    [contribution] = scan_collect(root, ["orders.py"])
    assert "PY_MODULE_ID_COLLISION" in _diag_codes(contribution)


def test_scan_is_deterministic_and_sorted(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "pkg/__init__.py": "",
            "pkg/a.py": "class A:\n    pass\n",
            "pkg/b.py": "class B:\n    pass\n",
        }
    )
    first = scan_collect(root, ["pkg/b.py", "pkg/a.py"])
    second = scan_collect(root, ["pkg/a.py", "pkg/b.py"])
    assert [c["owner_key"] for c in first] == [c["owner_key"] for c in second]
    # Inputs are emitted in sorted relative-path order regardless of request order.
    assert [c["owner_key"] for c in first] == [
        "knossos.python:file:pkg/a.py",
        "knossos.python:file:pkg/b.py",
    ]


def test_oversized_file_costs_only_itself(worker: ModuleType, project, scan_collect) -> None:
    # The path is well-formed, so the request succeeds and the file arrives as a
    # diagnostic-only contribution; aborting would discard every other file's facts.
    root = project({"big.py": "x = 1\n" * 100, "small.py": "y = 2\n"})
    contributions = scan_collect(root, ["big.py", "small.py"], limits={"max_files": 100000, "max_file_bytes": 40})
    by_owner = {c["owner_key"]: c for c in contributions}
    assert _diag_codes(by_owner["knossos.python:file:big.py"]) == ["PY_UNSCANNABLE_FILE"]
    assert by_owner["knossos.python:file:big.py"]["nodes"] == []
    assert by_owner["knossos.python:file:small.py"]["nodes"] != []


def test_unsafe_path_aborts_request(worker: ModuleType, project, scan_collect) -> None:
    root = project({"ok.py": "x = 1\n"})
    with pytest.raises(ValueError):
        scan_collect(root, ["../escape.py"])


def test_attribute_receivers_resolve_instead_of_inventing_members(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # `self.helper.use()` names a method of whatever `self.helper` holds. Reading
    # it as a member of the enclosing class invents `Owner::helper.use`, a symbol
    # no file declares, and leaves the real method looking unreferenced.
    #
    # Each receiver calls a different member, because identical relationships are
    # deduplicated and a shared member would hide two of the three failing.
    (tmp_path / "mod.py").write_text(
        "class Helper:\n"
        "    def injected_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def built_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def local_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def param_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Owner:\n"
        "    def __init__(self, injected: Helper) -> None:\n"
        "        self.injected = injected\n"
        "        self.built = Helper()\n"
        "\n"
        "    def run(self, passed: Helper) -> None:\n"
        "        self.injected.injected_call()\n"
        "        self.built.built_call()\n"
        "        local = Helper()\n"
        "        local.local_call()\n"
        "        passed.param_call()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    calls = sorted(
        target
        for kind, source, target in _edges(contribution)
        if kind == "calls" and source == "py:method:mod.Owner::run"
    )
    assert calls == [
        "py:class:mod.Helper",
        "py:method:mod.Helper::built_call",
        "py:method:mod.Helper::injected_call",
        "py:method:mod.Helper::local_call",
        "py:method:mod.Helper::param_call",
    ]
    assert not any("." in target.split("::", 1)[1] for _, _, target in _edges(contribution) if "::" in target), (
        "no edge may name a member containing a dot"
    )


def test_a_call_through_an_attribute_chain_resolves_when_every_link_is_typed(
    worker: ModuleType, project, scan_collect
) -> None:
    # `self.index.layout.canonical()` calls a method of whatever `layout` holds
    # on whatever `self.index` holds. Each link is typed by what the owning
    # class declares: its `__init__` assigning a constructor call, or a class
    # body annotation. One untyped link leaves the call untyped.
    root = project(
        {
            "pkg/__init__.py": "",
            "pkg/layout.py": (
                "class Layout:\n"
                "    def canonical(self) -> str:\n"
                "        return ''\n"
                "\n"
                "    def environment(self) -> str:\n"
                "        return ''\n"
                "\n"
                "    def annotated(self) -> str:\n"
                "        return ''\n"
            ),
            "pkg/index.py": (
                "from pkg.layout import Layout\n"
                "\n"
                "\n"
                "class Index:\n"
                "    def __init__(self) -> None:\n"
                "        self.layout = Layout()\n"
                "        self.loose = make()\n"
                "\n"
                "\n"
                "class Typed:\n"
                "    layout: Layout\n"
                "\n"
                "\n"
                "def make() -> object:\n"
                "    return object()\n"
            ),
            "pkg/use.py": (
                "from pkg.index import Index, Typed\n"
                "\n"
                "\n"
                "class Collector:\n"
                "    def __init__(self, index: Index, typed: Typed) -> None:\n"
                "        self.index = index\n"
                "        self.typed = typed\n"
                "\n"
                "    def run(self) -> None:\n"
                "        self.index.layout.canonical()\n"
                "        self.typed.layout.annotated()\n"
                "        self.index.loose.untyped_call()\n"
                "\n"
                "\n"
                "def scan() -> None:\n"
                "    index = Index()\n"
                "    index.layout.environment()\n"
            ),
        }
    )

    contributions = scan_collect(root, ["pkg/layout.py", "pkg/index.py", "pkg/use.py"])
    use = next(c for c in contributions if c["owner_key"].endswith(":pkg/use.py"))

    calls = sorted(t for kind, _, t in _edges(use) if kind == "calls" and t.startswith("py:method:pkg.layout."))
    assert calls == [
        "py:method:pkg.layout.Layout::annotated",
        "py:method:pkg.layout.Layout::canonical",
        "py:method:pkg.layout.Layout::environment",
    ]
    assert "untyped_call" in _module_untyped(use)


def test_an_attribute_assigned_more_than_once_is_not_typed_by_its_constructor(
    worker: ModuleType, project, scan_collect
) -> None:
    # `__init__` typing an attribute only answers when it is the class's one
    # assignment of it: assigned twice in `__init__`, or again in another
    # method, the attribute may hold anything by the time it is read. A class
    # body annotation still decides, whatever the methods assign.
    root = project(
        {
            "pkg/__init__.py": "",
            "pkg/a.py": (
                "class Foo:\n"
                "    def run(self) -> None:\n"
                "        pass\n"
                "\n"
                "\n"
                "class Bar:\n"
                "    def run(self) -> None:\n"
                "        pass\n"
            ),
            "pkg/holder.py": (
                "from pkg.a import Bar, Foo\n"
                "\n"
                "\n"
                "class Holder:\n"
                "    def __init__(self) -> None:\n"
                "        self.twice = Foo()\n"
                "        self.twice = Bar()\n"
                "        self.swapped = Foo()\n"
                "\n"
                "    def swap(self, thing: object) -> None:\n"
                "        self.swapped = thing\n"
                "\n"
                "\n"
                "class Annotated:\n"
                "    held: Foo\n"
                "\n"
                "    def __init__(self) -> None:\n"
                "        self.held = Bar()\n"
                "\n"
                "    def swap(self, thing: Foo) -> None:\n"
                "        self.held = thing\n"
            ),
            "pkg/use.py": (
                "from pkg.holder import Annotated, Holder\n"
                "\n"
                "\n"
                "def twice(h: Holder) -> None:\n"
                "    h.twice.run()\n"
                "\n"
                "\n"
                "def swapped(h: Holder) -> None:\n"
                "    h.swapped.run()\n"
                "\n"
                "\n"
                "def annotated(a: Annotated) -> None:\n"
                "    a.held.run()\n"
            ),
        }
    )

    contributions = scan_collect(root, ["pkg/a.py", "pkg/holder.py", "pkg/use.py"])
    use = next(c for c in contributions if c["owner_key"].endswith(":pkg/use.py"))

    calls = sorted((s, t) for kind, s, t in _edges(use) if kind == "calls" and t.startswith("py:method:pkg.a."))
    assert calls == [("py:function:pkg.use.annotated", "py:method:pkg.a.Foo::run")]


def test_a_receiver_reassigned_to_something_untracked_stops_resolving(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # The type is inferred from local flow, so it has to be given up when the
    # flow stops supporting it, rather than attributing a later call to a class
    # the receiver no longer holds.
    (tmp_path / "mod.py").write_text(
        "class Helper:\n"
        "    def use(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "def run(source) -> None:\n"
        "    held = Helper()\n"
        "    held = source.anything()\n"
        "    held.use()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    assert "py:method:mod.Helper::use" not in [
        target for kind, source, target in _edges(contribution) if kind == "calls"
    ]


def test_a_tracked_local_propagates_through_a_passthrough_assignment(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # A receiver is resolved against the local and parameter stacks both, so a
    # name assigned from one of them has to carry the same type across. Reading
    # only the parameter stack made `other = passed` propagate while
    # `other = local` did not, for no difference either name can observe.
    (tmp_path / "mod.py").write_text(
        "class Helper:\n"
        "    def copied_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def stored_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Owner:\n"
        "    def run(self) -> None:\n"
        "        local = Helper()\n"
        "        copied = local\n"
        "        copied.copied_call()\n"
        "        self.stored = local\n"
        "        self.stored.stored_call()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    calls = sorted(
        target
        for kind, source, target in _edges(contribution)
        if kind == "calls" and source == "py:method:mod.Owner::run"
    )
    assert calls == [
        "py:class:mod.Helper",
        "py:method:mod.Helper::copied_call",
        "py:method:mod.Helper::stored_call",
    ]


def test_a_parameter_reassigned_to_something_untracked_stops_resolving(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # The local stack gives up a name reassigned to something untracked, but the
    # annotation outlives the assignment: unless the parameter is given up with
    # it, the stale annotation answers for a name that no longer holds it.
    (tmp_path / "mod.py").write_text(
        "class Helper:\n"
        "    def use(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "def run(held: Helper, source) -> None:\n"
        "    held = source.anything()\n"
        "    held.use()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    assert "py:method:mod.Helper::use" not in [
        target for kind, source, target in _edges(contribution) if kind == "calls"
    ]


def _module_untyped(contribution: dict) -> list[str]:
    module = next(node for node in contribution["nodes"] if node["kind"] == "module")
    return module["attributes"].get("unresolved_member_calls", [])


def test_a_class_body_annotation_types_the_instance_attribute(worker: ModuleType, tmp_path: Path, scan_collect) -> None:
    # `index: Index` in a class body declares what every instance's `index`
    # holds, as a dataclass field or a mixin's requirement does. Without it the
    # call is untyped and every method by that name reads as possibly dead.
    (tmp_path / "mod.py").write_text(
        "class Index:\n"
        "    def bare_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def default_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def early_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def kept_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Other:\n"
        "    def kept_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Mixin:\n"
        "    def early(self) -> None:\n"
        "        self.later.early_call()\n"
        "\n"
        "    bare: Index\n"
        "    default: Index | None = None\n"
        "    later: Index\n"
        "    untracked: Index\n"
        "    shadowed: Index\n"
        "\n"
        "    def __init__(self, source) -> None:\n"
        "        self.untracked = source.make()\n"
        "        self.shadowed = Other()\n"
        "\n"
        "    def run(self) -> None:\n"
        "        self.bare.bare_call()\n"
        "        self.default.default_call()\n"
        "        self.untracked.kept_call()\n"
        "        self.shadowed.kept_call()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    calls = sorted(
        (source.rsplit("::", 1)[1], target)
        for kind, source, target in _edges(contribution)
        if kind == "calls" and source.startswith("py:method:mod.Mixin::")
    )
    # An assignment of an untracked value leaves the annotation to say; one of
    # another tracked class wins over it.
    assert calls == [
        ("__init__", "py:class:mod.Other"),
        ("early", "py:method:mod.Index::early_call"),
        ("run", "py:method:mod.Index::bare_call"),
        ("run", "py:method:mod.Index::default_call"),
        ("run", "py:method:mod.Index::kept_call"),
        ("run", "py:method:mod.Other::kept_call"),
    ]
    assert _module_untyped(contribution) == ["make"]


def test_a_class_body_annotation_is_no_local_of_the_function_around_the_class(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # A class declared in a function annotates its own attribute; the
    # function's `held` is whatever the function assigned it.
    (tmp_path / "mod.py").write_text(
        "class Helper:\n"
        "    def use(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "def run(held) -> None:\n"
        "    class Local:\n"
        "        held: Helper\n"
        "\n"
        "    held.use()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    assert "py:method:mod.Helper::use" not in [
        target for kind, source, target in _edges(contribution) if kind == "calls"
    ]
    assert _module_untyped(contribution) == ["use"]


def test_a_method_called_through_its_class_name_resolves(worker: ModuleType, project, scan_collect) -> None:
    # `Repo.build()` calls a static, class or plain method through the class
    # itself, imported, reached through its module, or declared here. A member
    # the class inherits is named on the class called; the core finds the base
    # that declares it. A local named like the class holds what was assigned.
    root = project(
        {
            "app/__init__.py": "",
            "app/repo.py": (
                "class Base:\n"
                "    @classmethod\n"
                "    def inherited(cls) -> None:\n"
                "        pass\n"
                "\n"
                "\n"
                "class Repo(Base):\n"
                "    @staticmethod\n"
                "    def build() -> None:\n"
                "        pass\n"
                "\n"
                "    @classmethod\n"
                "    def qualified(cls) -> None:\n"
                "        pass\n"
                "\n"
                "    def plain(self) -> None:\n"
                "        pass\n"
                "\n"
                "    def shadowed(self) -> None:\n"
                "        pass\n"
            ),
            "app/service.py": (
                "from pathlib import Path\n"
                "\n"
                "from app import repo\n"
                "from app.repo import Repo\n"
                "\n"
                "\n"
                "class Local:\n"
                "    @staticmethod\n"
                "    def own() -> None:\n"
                "        pass\n"
                "\n"
                "\n"
                "def run(item) -> None:\n"
                "    Repo.build()\n"
                "    Repo.inherited()\n"
                "    repo.Repo.qualified()\n"
                "    Repo.plain(item)\n"
                "    Local.own()\n"
                "    Path.cwd()\n"
                "\n"
                "\n"
                "def shadow(Repo) -> None:\n"
                "    Repo.shadowed()\n"
            ),
        }
    )

    [contribution] = scan_collect(root, ["app/service.py"])

    calls = sorted(
        (source.rsplit(".", 1)[1], target) for kind, source, target in _edges(contribution) if kind == "calls"
    )
    assert calls == [
        ("run", "py:method:app.repo.Repo::build"),
        ("run", "py:method:app.repo.Repo::inherited"),
        ("run", "py:method:app.repo.Repo::plain"),
        ("run", "py:method:app.repo.Repo::qualified"),
        ("run", "py:method:app.service.Local::own"),
    ]
    # A class outside the project is no class to type by.
    assert _module_untyped(contribution) == ["cwd", "shadowed"]


def test_a_plain_string_annotation_types_like_the_bare_name(worker: ModuleType, tmp_path: Path, scan_collect) -> None:
    # `"Repo"` is how an annotation names a class declared further down or
    # imported for type checking only; it means what `Repo` means.
    (tmp_path / "mod.py").write_text(
        "class Owner:\n"
        '    held: "Repo"\n'
        "\n"
        '    def run(self, passed: "Repo") -> None:\n'
        "        passed.param_call()\n"
        "        self.held.body_call()\n"
        '        local: "Repo" = make()\n'
        "        local.local_call()\n"
        "\n"
        "\n"
        "class Repo:\n"
        "    def param_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def body_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def local_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "def make():\n"
        "    return Repo()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    calls = sorted(
        target for kind, source, target in _edges(contribution) if kind == "calls" and source.endswith("::run")
    )
    assert calls == [
        "py:function:mod.make",
        "py:method:mod.Repo::body_call",
        "py:method:mod.Repo::local_call",
        "py:method:mod.Repo::param_call",
    ]
    assert _module_untyped(contribution) == []


def test_a_base_or_mixin_annotation_in_the_same_module_types_a_subclass(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    # A mixin states what the class mixing it in provides; a subclass's
    # `self.index` holds what the nearest class annotating it says.
    (tmp_path / "mod.py").write_text(
        "class Index:\n"
        "    def lookup(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Cache:\n"
        "    def lookup(self) -> None:\n"
        "        pass\n"
        "\n"
        "    def grand_call(self) -> None:\n"
        "        pass\n"
        "\n"
        "\n"
        "class Root:\n"
        "    store: Cache\n"
        "\n"
        "\n"
        "class Base(Root):\n"
        "    index: Cache\n"
        "\n"
        "\n"
        "class Mixin:\n"
        "    other: Index\n"
        "\n"
        "\n"
        "class Child(Base, Mixin):\n"
        "    index: Index\n"
        "\n"
        "    def run(self) -> None:\n"
        "        self.index.lookup()\n"
        "        self.other.lookup()\n"
        "        self.store.grand_call()\n",
        encoding="utf-8",
    )

    [contribution] = scan_collect(tmp_path, ["mod.py"])

    # One fact per call site: the core collapses the two `lookup` calls.
    calls = sorted(
        target for kind, source, target in _edges(contribution) if kind == "calls" and source.endswith("::run")
    )
    assert calls == ["py:method:mod.Cache::grand_call", "py:method:mod.Index::lookup", "py:method:mod.Index::lookup"]
    assert _module_untyped(contribution) == []


def test_a_base_annotation_in_another_module_types_a_subclass(worker: ModuleType, project, scan_collect) -> None:
    # The base, and the base it derives from, are declared in other modules:
    # what their bodies annotate is read with their modules, and the reads are
    # named by the file whose calls they type.
    root = project(
        {
            "app/__init__.py": "",
            "app/index.py": "class Index:\n    def lookup(self) -> None:\n        pass\n",
            "app/root.py": "from app.index import Index\n\n\nclass Root:\n    index: Index\n",
            "app/base.py": "from app.root import Root\n\n\nclass Base(Root):\n    pass\n",
            "app/child.py": (
                "from app.base import Base\n"
                "\n"
                "\n"
                "class Child(Base):\n"
                "    def run(self) -> None:\n"
                "        self.index.lookup()\n"
            ),
        }
    )

    [contribution] = scan_collect(root, ["app/child.py"])

    assert ("calls", "py:method:app.child.Child::run", "py:method:app.index.Index::lookup") in _edges(contribution)
    assert _module_untyped(contribution) == []
    assert {"app/base.py", "app/root.py", "app/index.py"} <= set(contribution["reads"])


def test_a_base_named_through_its_module_is_followed_across_files(worker: ModuleType, project, scan_collect) -> None:
    # `class Mid(models.Root)` and `class Base(m.Mid)` name their bases through
    # an imported module, as `from ... import` would by name. The annotation
    # two modules up still types the subclass, an annotation named through a
    # module (`index: idx.Index`) too, and the reads are named by the file
    # whose call they type.
    root = project(
        {
            "app/__init__.py": "",
            "app/index.py": "class Index:\n    def lookup(self) -> None:\n        pass\n",
            "app/models.py": "from app import index as idx\n\n\nclass Root:\n    index: idx.Index\n",
            "app/mid.py": "import app.models\n\n\nclass Mid(app.models.Root):\n    pass\n",
            "app/base.py": "import app.mid as m\n\n\nclass Base(m.Mid):\n    pass\n",
            "app/child.py": (
                "from app import base\n"
                "\n"
                "\n"
                "class Child(base.Base):\n"
                "    def run(self) -> None:\n"
                "        self.index.lookup()\n"
            ),
        }
    )

    [contribution] = scan_collect(root, ["app/child.py"])

    edges = _edges(contribution)
    assert ("extends", "py:class:app.child.Child", "py:class:app.base.Base") in edges
    assert ("calls", "py:method:app.child.Child::run", "py:method:app.index.Index::lookup") in edges
    assert _module_untyped(contribution) == []
    assert {"app/base.py", "app/mid.py", "app/models.py", "app/index.py"} <= set(contribution["reads"])


def test_unreadable_file_costs_only_itself(monkeypatch, worker: ModuleType, project, scan_collect) -> None:
    """A file that vanishes between validation and the read.

    `safe_file` stats the path, then the loop reads it — another process can
    delete or chmod it in between, and the read raises OSError. That escaped the
    per-file handlers and aborted the whole batch, discarding facts for every
    sibling, which is exactly what the loop's isolation is meant to prevent.
    """
    root = project({"good.py": "x = 1\n", "gone.py": "y = 2\n"})
    real_read = worker.read_bounded

    def flaky(path, max_bytes):  # type: ignore[no-untyped-def]
        if path.name == "gone.py":
            raise OSError("No such file or directory")
        return real_read(path, max_bytes)

    patch_everywhere(monkeypatch, worker, "read_bounded", flaky)
    contributions = {c["owner_key"].rsplit(":", 1)[-1]: c for c in scan_collect(root, ["good.py", "gone.py"])}

    assert _diag_codes(contributions["gone.py"]) == ["PY_UNSCANNABLE_FILE"]
    assert contributions["good.py"]["nodes"]  # unaffected by the sibling failure


def test_top_level_relative_import_emits_no_empty_module_edge(worker: ModuleType, tmp_path: Path, scan_collect) -> None:
    # `from . import x` in a module with no parent package resolves to nothing.
    # Emitting `py:module:` for it produced a reference the graph cannot name.
    (tmp_path / "toplevel.py").write_text("from . import helper\n", encoding="utf-8")
    [contribution] = scan_collect(tmp_path, ["toplevel.py"])
    assert all(edge["target"] != "py:module:" for edge in contribution["edges"])
    assert "PY_UNRESOLVED_RELATIVE_IMPORT" in _diag_codes(contribution)


def test_package_relative_import_still_emits_its_module_edge(worker: ModuleType, project, scan_collect) -> None:
    # The guard must not swallow a relative import that does resolve, here to the sibling it names.
    root = project({"pkg/__init__.py": "", "pkg/a.py": "from . import b\n", "pkg/b.py": "VALUE = 1\n"})
    [contribution] = scan_collect(root, ["pkg/a.py"])
    assert ("imports", "py:module:pkg.a", "py:module:pkg.b") in _edges(contribution)
    assert "PY_UNRESOLVED_RELATIVE_IMPORT" not in _diag_codes(contribution)


def test_flask_app_route_decorator_emits_route_nodes(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Flask\n"
                "app = Flask(__name__)\n"
                "@app.route('/health', methods=['GET'])\n"
                "def health() -> dict:\n"
                "    return {'ok': True}\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    routes = [node for node in contribution["nodes"] if node["kind"] == "route"]
    assert len(routes) == 1
    assert routes[0]["canonical_name"] == "GET /health => app.health"
    assert routes[0]["attributes"]["framework"] == "flask"
    handler = next(
        node for node in contribution["nodes"] if node["kind"] == "function" and node["canonical_name"] == "app.health"
    )
    assert "flask.route_handler" in handler["attributes"]["python_framework_roles"]
    assert ("routes_to", routes[0]["local_id"], handler["local_id"]) in _edges(contribution)


def test_flask_route_defaults_to_get_and_blueprint_prefix_applies(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "web.py": (
                "from flask import Blueprint\n"
                "bp = Blueprint('pages', __name__, url_prefix='/pages')\n"
                "@bp.route('/about')\n"
                "def about() -> str:\n"
                "    return 'about'\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["web.py"])
    routes = [node for node in contribution["nodes"] if node["kind"] == "route"]
    assert len(routes) == 1
    assert routes[0]["canonical_name"] == "GET /pages/about => web.about"


def test_flask_typed_app_blueprint_mount_and_route_methods(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Blueprint, Flask\n"
                "app: Flask = Flask(__name__)\n"
                "api: Blueprint = Blueprint('api', __name__, url_prefix='/api')\n"
                "@api.route('/items', methods=('GET', 'POST'))\n"
                "def items() -> str:\n"
                "    return ''\n"
                "app.register_blueprint(api, url_prefix='/v1')\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    routes = {node["canonical_name"] for node in contribution["nodes"] if node["kind"] == "route"}
    assert {"GET /api/items => app.items", "POST /api/items => app.items"} <= routes
    assert ("mounts", "py:module:app", "py:router:app.api") in _edges(contribution)


def test_flask_multiple_methods_and_add_url_rule(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Flask, request\n"
                "app = Flask(__name__)\n"
                "@app.route('/submit', methods=['POST', 'PUT'])\n"
                "def submit() -> str:\n"
                "    return ''\n"
                "def render() -> str:\n"
                "    return ''\n"
                "app.add_url_rule('/raw', view_func=render)\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    routes = {node["canonical_name"] for node in contribution["nodes"] if node["kind"] == "route"}
    assert {"POST /submit => app.submit", "PUT /submit => app.submit", "GET /raw => app.render"} <= routes


def test_flask_alias_and_positional_add_url_rule_are_resolved(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Flask as Application\n"
                "app = Application(__name__)\n"
                "def render() -> str:\n"
                "    return ''\n"
                "app.add_url_rule('/raw', 'raw', render)\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    routes = {node["canonical_name"] for node in contribution["nodes"] if node["kind"] == "route"}
    assert "GET /raw => app.render" in routes


def test_flask_empty_methods_and_a_rule_in_a_variable_are_skipped(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Flask\n"
                "app = Flask(__name__)\n"
                "@app.route('/never', methods=[])\n"
                "def never() -> str:\n"
                "    return ''\n"
                "def render() -> str:\n"
                "    return ''\n"
                "rule = '/users'\n"
                "app.add_url_rule(rule, view_func=render)\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    assert not any(node["kind"] == "route" for node in contribution["nodes"])
    assert "PY_DYNAMIC_ROUTE_PATH" in _diag_codes(contribution)


def test_flask_routes_with_parameters_keep_their_templates(worker: ModuleType, project, scan_collect) -> None:
    root = project(
        {
            "app.py": (
                "from flask import Flask\n"
                "app = Flask(__name__)\n"
                "@app.route('/users/<int:user_id>')\n"
                "def user(user_id: int) -> str:\n"
                "    return ''\n"
                "def render(slug: str) -> str:\n"
                "    return ''\n"
                "app.add_url_rule('/pages/<slug>', view_func=render)\n"
            )
        }
    )
    [contribution] = scan_collect(root, ["app.py"])
    routes = {node["canonical_name"] for node in contribution["nodes"] if node["kind"] == "route"}
    assert routes == {"GET /users/<int:user_id> => app.user", "GET /pages/<slug> => app.render"}
    assert "PY_DYNAMIC_ROUTE_PATH" not in _diag_codes(contribution)


def test_own_declarations_come_from_the_hashed_bytes(worker: ModuleType, project) -> None:
    # An importer earlier in the batch makes the index read `pkg/b.py` on its
    # own. If the file changes before `_scan_one` reads and hashes it, the
    # file's own local references must resolve against the bytes it hashed,
    # never against the declarations cached from the earlier read.
    root = project(
        {
            "pkg/__init__.py": "",
            "pkg/b.py": "class Old:\n    pass\n",
        }
    )
    index = worker.ProjectModuleIndex(root.resolve(), 2_000_000)
    assert index.module_declarations("pkg.b") == {"Old": "py:class:pkg.b.Old"}
    source = b"class Base:\n    pass\n\n\nclass Child(Base):\n    pass\n"
    (root / "pkg/b.py").write_bytes(source)

    contribution, _ = worker._scan_one((root / "pkg/b.py").resolve(), "pkg/b.py", index)

    assert contribution["content_hash"] == hashlib.sha256(source).hexdigest()
    assert ("extends", "py:class:pkg.b.Child", "py:class:pkg.b.Base") in _edges(contribution)


def test_routes_declared_inside_a_register_function_are_discovered(scan_collect, project) -> None:
    # The register-function pattern hands the app in rather than creating it, so
    # gating route discovery on assignment alone left every route declared this
    # way invisible: no route node, no handler role, and no inbound edge, so
    # each handler read as unreferenced dead code.
    root = project(
        {
            "endpoints.py": (
                "from fastapi import FastAPI\n"
                "\n"
                "def register(app: FastAPI) -> None:\n"
                "    @app.get('/api/health')\n"
                "    def health_check() -> dict:\n"
                "        return {}\n"
            )
        }
    )

    nodes = [n for c in scan_collect(root, ["endpoints.py"]) for n in c["nodes"]]

    handler = next(n for n in nodes if n["canonical_name"].endswith("health_check"))
    assert handler["attributes"]["python_framework_roles"] == ["fastapi.route_handler"]
    assert any(n["kind"] == "route" and "/api/health" in n["canonical_name"] for n in nodes)


def test_an_app_parameter_does_not_outlive_the_function_that_declared_it(scan_collect, project) -> None:
    # The registration is scoped: a later same-named parameter that is not an
    # app must not inherit route discovery from the earlier one.
    root = project(
        {
            "endpoints.py": (
                "from fastapi import FastAPI\n"
                "\n"
                "def register(app: FastAPI) -> None:\n"
                "    @app.get('/api/health')\n"
                "    def health_check() -> dict:\n"
                "        return {}\n"
                "\n"
                "def unrelated(app: str) -> None:\n"
                "    @app.get('/not-a-route')\n"
                "    def nope() -> dict:\n"
                "        return {}\n"
            )
        }
    )

    nodes = [n for c in scan_collect(root, ["endpoints.py"]) for n in c["nodes"]]

    assert not any(n["kind"] == "route" and "/not-a-route" in n["canonical_name"] for n in nodes)
    nope = next(n for n in nodes if n["canonical_name"].endswith("nope"))
    assert nope["attributes"]["python_framework_roles"] == []


def test_a_function_held_in_a_dispatch_table_is_referenced(scan_collect, project) -> None:
    # Nothing calls these, so with only `calls` edges every function reached
    # through a registry read as unreferenced dead code.
    root = project(
        {
            "registry.py": (
                "def derive_a() -> int:\n    return 1\n"
                "\n"
                "def derive_b() -> int:\n    return 2\n"
                "\n"
                "DERIVATIONS = {\n"
                "    'a': (derive_a, 'the a count'),\n"
                "    'b': (derive_b, 'the b count'),\n"
                "}\n"
            )
        }
    )

    edges = [e for c in scan_collect(root, ["registry.py"]) for e in c["edges"]]
    referenced = {e["target"] for e in edges if e["kind"] == "references"}

    assert "py:function:registry.derive_a" in referenced
    assert "py:function:registry.derive_b" in referenced


def test_a_function_passed_or_collected_as_a_value_is_referenced(scan_collect, project) -> None:
    # A function handed to another call (a callback, a registration) or
    # collected into a value runs through whatever receives it, so it is a
    # real use. Reading it as none reported every handler registered that way
    # as dead.
    root = project(
        {
            "narrow.py": (
                "def helper() -> int:\n    return 1\n"
                "\n"
                "def wrap(value: object) -> object:\n    return value\n"
                "\n"
                "WRAPPED = wrap(helper)\n"
                "MAPPED = [helper for _ in range(3)]\n"
            )
        }
    )

    edges = [e for c in scan_collect(root, ["narrow.py"]) for e in c["edges"]]
    referenced = {e["target"] for e in edges if e["kind"] == "references"}

    assert "py:function:narrow.helper" in referenced


def test_routes_register_through_a_qualified_fastapi_annotation(scan_collect, project) -> None:
    # `import fastapi` binds the module, not the class, so an exact lookup of
    # "fastapi.FastAPI" finds nothing and every route in the function is lost.
    root = project(
        {
            "endpoints.py": (
                "import fastapi\n"
                "\n"
                "def register(app: fastapi.FastAPI) -> None:\n"
                "    @app.get('/api/health')\n"
                "    def health_check() -> dict:\n"
                "        return {}\n"
            )
        }
    )

    nodes = [n for c in scan_collect(root, ["endpoints.py"]) for n in c["nodes"]]

    handler = next(n for n in nodes if n["canonical_name"].endswith("health_check"))
    assert handler["attributes"]["python_framework_roles"] == ["fastapi.route_handler"]


def test_routes_register_through_an_aliased_fastapi_import(scan_collect, project) -> None:
    root = project(
        {
            "endpoints.py": (
                "import fastapi as fa\n"
                "\n"
                "def register(router: fa.APIRouter) -> None:\n"
                "    @router.get('/api/items')\n"
                "    def list_items() -> dict:\n"
                "        return {}\n"
            )
        }
    )

    nodes = [n for c in scan_collect(root, ["endpoints.py"]) for n in c["nodes"]]

    handler = next(n for n in nodes if n["canonical_name"].endswith("list_items"))
    assert handler["attributes"]["python_framework_roles"] == ["fastapi.route_handler"]


# The interpreter flags the core launches the worker with. The source of truth
# is the python descriptor in src/Scan/LanguageDescriptor.php; keep the two in
# step. `-W ignore::SyntaxWarning` is what keeps parser warnings off stderr.
LAUNCH_FLAGS = ["-I", "-B", "-W", "ignore::SyntaxWarning"]


def test_invalid_escape_sequences_leave_stderr_empty(tmp_path: Path) -> None:
    import json
    import subprocess
    import sys

    from conftest import WORKER_PATH

    # Python 3.12+ warns on stderr for each invalid escape the parser meets; a
    # file full of them must not turn the worker's stderr into noise.
    (tmp_path / "a.py").write_text("import re\n" + 're.compile("\\d")\n' * 2000, encoding="utf-8")
    (tmp_path / "b.py").write_text("def f():\n    return 1\n", encoding="utf-8")
    requests = [
        {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}},
        {
            "jsonrpc": "2.0",
            "id": 2,
            "method": "scan",
            "params": {
                "root": str(tmp_path),
                "limits": {"max_files": 100000, "max_file_bytes": 2000000},
                "files": ["a.py", "b.py"],
            },
        },
        {"jsonrpc": "2.0", "id": 3, "method": "shutdown", "params": {}},
    ]

    child = subprocess.run(
        [sys.executable, *LAUNCH_FLAGS, str(WORKER_PATH)],
        input="".join(json.dumps(request) + "\n" for request in requests),
        capture_output=True,
        text=True,
        timeout=60,
        check=True,
    )

    assert child.stderr == ""
    frames = [json.loads(line) for line in child.stdout.splitlines()]
    contributions = [frame["params"] for frame in frames if frame.get("method") == "scan/contribution"]
    assert len(contributions) == 2
    assert all(contribution["nodes"] for contribution in contributions)


def test_directory_name_that_is_not_utf8_does_not_break_output(
    worker: ModuleType, tmp_path: Path, scan_collect
) -> None:
    import json
    import os

    try:
        os.mkdir(os.path.join(os.fsencode(tmp_path), b"caf\xe9"))
    except OSError:
        pytest.skip("filesystem rejects non-UTF-8 names")
    (tmp_path / "m.py").write_text("def f():\n    return 1\n", encoding="utf-8")
    emitted: list[dict] = []
    result = worker.scan(
        {"root": str(tmp_path), "limits": {"max_files": 100000, "max_file_bytes": 2000000}, "files": ["m.py"]},
        emitted.append,
    )
    assert len(emitted) == 1
    for key in result["input_hashes"]:
        key.encode("utf-8")
    for part in worker.input_hash_parts(result["input_hashes"]):
        json.dumps(part, ensure_ascii=False).encode("utf-8")


def test_directory_name_with_a_control_character_is_not_reported_as_read(worker: ModuleType, tmp_path: Path) -> None:
    # Discovery cannot name such a directory, so a probe below it would be a
    # read of a path the core has no file for.
    try:
        (tmp_path / "a\nb").mkdir()
    except OSError:
        pytest.skip("filesystem rejects control characters in names")
    (tmp_path / "m.py").write_text("def f():\n    return 1\n", encoding="utf-8")
    emitted: list[dict] = []
    result = worker.scan(
        {"root": str(tmp_path), "limits": {"max_files": 100000, "max_file_bytes": 2000000}, "files": ["m.py"]},
        emitted.append,
    )
    assert len(emitted) == 1
    assert [key for key in result["input_hashes"] if any(ord(c) < 32 or ord(c) == 127 for c in key)] == []


def test_frames_stay_ascii_even_for_names_that_are_not_valid_unicode(worker: ModuleType, capsys) -> None:
    worker.write({"path": "caf\udce9/m.py"})
    out = capsys.readouterr().out
    assert out.isascii()
    assert out.endswith("\n")
