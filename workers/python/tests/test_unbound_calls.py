"""A call of a method through its class hands the receiver as an argument, and its `calls` edge says so (G4-10)."""

from __future__ import annotations

REPO = "class Repo:\n    def save(self, item: int) -> int:\n        return item\n"


def _calls(project, scan_collect, source: str) -> list[tuple[str, int, dict]]:
    root = project({"repo.py": REPO, "service.py": source})
    [contribution] = [item for item in scan_collect(root, ["service.py"]) if item["owner_key"].endswith("service.py")]
    return [
        (edge["target"], edge["evidence"]["start_line"], edge["attributes"])
        for edge in contribution["edges"]
        if edge["kind"] == "calls" and edge["target"].startswith("py:method:")
    ]


def _end(source: str, expression: str) -> int:
    return source.encode().index(expression.encode()) + len(expression.encode()) - 1


def test_a_method_called_through_its_class_is_unbound(project, scan_collect) -> None:
    source = (
        "import repo\nfrom repo import Repo\n\n\ndef store(item):\n    keeper = Repo()\n"
        "    Repo.save(keeper, item)\n    repo.Repo.save(keeper, item)\n    keeper.save(item)\n    Repo().save(item)\n"
    )

    ends = [i for i, char in enumerate(source.encode()) if char == ord(")")]
    assert _calls(project, scan_collect, source) == [
        ("py:method:repo.Repo::save", 7, {"unbound": True, "_call_end": ends[2]}),
        ("py:method:repo.Repo::save", 8, {"unbound": True, "_call_end": ends[3]}),
        ("py:method:repo.Repo::save", 9, {"_call_end": ends[4]}),
        ("py:method:repo.Repo::save", 10, {"_call_end": ends[6]}),
    ]


def test_a_class_method_reached_through_self_or_cls_is_bound(project, scan_collect) -> None:
    source = (
        "from repo import Repo\n\n\nclass Cached(Repo):\n    def save(self, item: int) -> int:\n"
        "        return Repo.save(self, item)\n\n"
        "    def again(self, item: int) -> int:\n        return self.save(item)\n"
    )

    calls = _calls(project, scan_collect, source)

    # An explicit base call hands `self` on as its first argument; `self.save()` binds it.
    assert (
        "py:method:repo.Repo::save",
        6,
        {"unbound": True, "_call_end": _end(source, "Repo.save(self, item)")},
    ) in calls
    assert (
        "py:method:service.Cached::save",
        9,
        {"_call_end": _end(source, "self.save(item)")},
    ) in calls


def test_call_end_bytes(project, scan_collect) -> None:
    source = (
        "\ufeff# 🌿\r\nfrom repo import Repo\r\n"
        "def f(r: Repo):\r\n"
        "    v = '🌿'; r.save(r.save(1)); r.save(\r\n        2)\r\n"
    )
    calls = _calls(project, scan_collect, source)
    assert (
        sorted(attrs.get("_call_end", -1) for _, _, attrs in calls)
        == [i for i, byte in enumerate(source.encode()) if byte == ord(")")][1:]
    )


def test_cookie_changes_ast_column_width(project, scan_collect) -> None:
    raw = b"# coding: latin-1\r\nfrom repo import Repo\r\ndef f(r: Repo): v = '\xe9'; r.save(1); r.save(2)"
    root = project({"repo.py": REPO})
    (root / "service.py").write_bytes(raw)
    [file] = scan_collect(root, ["service.py"])
    assert [edge["attributes"]["_call_end"] for edge in file["edges"] if edge["kind"] == "calls"] == [
        raw.index(b"1)") + 1,
        len(raw) - 1,
    ]


def test_non_ascii_coding_comment_keeps_parsed_calls(project, scan_collect) -> None:
    raw = b"# coding: latin-1 \xe9\ndef f(): pass\ndef g(): f();f()\n"
    root = project({})
    (root / "service.py").write_bytes(raw)
    [file] = scan_collect(root, ["service.py"])
    assert file["diagnostics"] == []
    assert [edge["attributes"]["_call_end"] for edge in file["edges"] if edge["kind"] == "calls"] == [
        raw.index(b"f();") + 2,
        raw.rindex(b"f()") + 2,
    ]


def test_unavailable_encoding_keeps_unlocated_calls(project, scan_collect, monkeypatch) -> None:
    def unavailable(readline):
        raise SyntaxError("encoding unavailable")

    monkeypatch.setattr("knossos_python.accumulator.tokenize.detect_encoding", unavailable)
    root = project({"service.py": "def f(): pass\ndef g(): f();f()\n"})
    [file] = scan_collect(root, ["service.py"])
    assert file["diagnostics"] == []
    assert [edge["attributes"] for edge in file["edges"] if edge["kind"] == "calls"] == [{}, {}]
