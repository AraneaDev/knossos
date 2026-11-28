from unittest import mock

from probes.svc import Api, use


# GS-15 (3): each planted test checks only that a double exists and runs no production code.


def test_a_planted_autospec_checked_only_for_existence():
    client = mock.create_autospec(Api)
    assert client is not None


def test_a_planted_patch_checked_only_for_existence():
    with mock.patch("probes.svc.Api") as client:
        assert client is not None


# Each twin below must stay silent.


def test_a_double_handed_to_production():
    api = mock.create_autospec(Api)
    api.fetch.return_value = [1]
    assert api is not None
    assert use(api) == 1


def test_a_real_object_checked_for_existence():
    api = Api()
    assert api is not None


def test_a_call_record_production_made():
    api = mock.MagicMock(spec=Api)
    use(api)
    api.fetch.assert_called_once_with()
