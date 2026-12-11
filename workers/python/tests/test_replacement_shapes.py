"""What a patch puts in a member's place: a tripwire that only raises, a spy on the original, or anything else."""

from __future__ import annotations

from typing import Any

from test_test_doubles import doubles, member

SERVICE = """\
class Service:
    def run(self) -> int:
        return self._load()

    def _load(self) -> int:
        return 1

    def _send(self) -> None:
        return None
"""


SHAPES = """\
from unittest.mock import AsyncMock, Mock, patch

import pytest

from service import Service


def test_side_effect_exception():
    with patch.object(Service, "_load", side_effect=AssertionError("read under isolation")):
        Service().run()


def test_side_effect_exception_class():
    with patch.object(Service, "_load", side_effect=RuntimeError):
        Service().run()


def test_def_that_only_raises(monkeypatch):
    def _refuse(*_a, **_k):
        \"\"\"Never called.\"\"\"
        raise AssertionError("read under isolation")

    monkeypatch.setattr(Service, "_load", _refuse)
    Service().run()


def test_def_that_fails(monkeypatch):
    def _refuse(*_a, **_k):
        pytest.fail("read under isolation")

    monkeypatch.setattr(Service, "_load", _refuse)
    Service().run()


def test_wraps_keyword():
    with patch.object(Service, "_load", wraps=Service._load):
        Service().run()


def test_def_calls_original(monkeypatch):
    service = Service()
    real = service._load
    calls = []

    def counting():
        calls.append(1)
        return real()

    monkeypatch.setattr(service, "_load", counting)
    service.run()


def test_mock_raising_as_new():
    with patch.object(Service, "_load", new=Mock(side_effect=ValueError("no"))):
        Service().run()


def test_stub():
    with patch.object(Service, "_load", return_value=2):
        Service().run()


def test_side_effect_list():
    with patch.object(Service, "_load", side_effect=[ValueError("no"), 2]):
        Service().run()


def test_def_that_records(monkeypatch):
    read = []

    def _record(*_a):
        read.append(True)
        return 2

    monkeypatch.setattr(Service, "_load", _record)
    Service().run()


async def test_seam():
    service = Service()
    deliver = AsyncMock(side_effect=[ValueError("locked"), None])
    with patch.object(service, "_send", deliver):
        await service._load()
"""


def _scan(project, scan_collect) -> dict[str, dict[str, Any]]:
    root = project({"service.py": SERVICE, "tests/test_it.py": SHAPES})
    found = doubles(scan_collect(root, ["service.py", "tests/test_it.py"]), "tests/test_it.py")
    return {position: attributes for position, (attributes, _target) in found.items()}


def _member(found: dict[str, dict[str, Any]], line: int, name: str) -> dict[str, Any]:
    [attributes] = [attributes for position, attributes in found.items() if position.startswith(f"{line}:")]
    return member(attributes, name)


def test_a_replacement_that_only_raises_is_a_tripwire(project, scan_collect) -> None:
    found = _scan(project, scan_collect)

    assert _member(found, 9, "_load")["replacement"] == "raises"
    assert _member(found, 14, "_load")["replacement"] == "raises"
    assert _member(found, 23, "_load")["replacement"] == "raises"
    assert _member(found, 31, "_load")["replacement"] == "raises"
    assert _member(found, 54, "_load")["replacement"] == "raises"


def test_a_replacement_that_calls_the_original_is_a_spy(project, scan_collect) -> None:
    found = _scan(project, scan_collect)

    assert _member(found, 36, "_load")["replacement"] == "wraps"
    assert _member(found, 49, "_load")["replacement"] == "wraps"


def test_any_other_replacement_has_no_shape(project, scan_collect) -> None:
    found = _scan(project, scan_collect)

    assert "replacement" not in _member(found, 59, "_load")
    assert "replacement" not in _member(found, 64, "_load")
    assert "replacement" not in _member(found, 75, "_load")


def test_a_private_member_the_test_calls_on_the_same_receiver_is_a_seam(project, scan_collect) -> None:
    found = _scan(project, scan_collect)

    assert _member(found, 81, "_send")["seam"] == "_load"
    assert "seam" not in _member(found, 59, "_load")
