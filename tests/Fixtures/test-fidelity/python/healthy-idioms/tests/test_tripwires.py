from unittest import mock

from members import Repo

# A tripwire proves a private member is never called, and a spy lets it run: neither is a stub of it.


def test_a_tripwire_side_effect():
    with mock.patch.object(Repo, "_protected", side_effect=AssertionError("never read")):
        Repo()


def test_a_tripwire_function(monkeypatch):
    def _refuse(*_a, **_k):
        raise AssertionError("never read")

    monkeypatch.setattr(Repo, "_protected", _refuse)
    Repo()


def test_a_spy_on_the_original():
    with mock.patch.object(Repo, "_protected", wraps=Repo._protected):
        Repo()
