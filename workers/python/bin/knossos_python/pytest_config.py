"""pytest's ``pythonpath``, read from one config file as pytest reads it.

pytest looks for its configuration in a directory's ``pytest.toml``,
``.pytest.toml``, ``pytest.ini``, ``.pytest.ini``, ``pyproject.toml``,
``tox.ini`` and ``setup.cfg``, in that order, and the first file holding a
pytest section is the configuration: the later ones are not read
(``_pytest/config/findpaths.py``, ``CONFIG_LOADERS_BY_NAME`` and
``locate_config``, pytest 9.2). :func:`pytest_pythonpath` answers for one
file; the caller walks the order. Only the root directory is modelled:
rootdir discovery from the invocation's arguments is not.
"""

import configparser
import shlex
import tomllib
from typing import Any

# pytest's config file names, in the order it tries them in one directory.
PYTEST_CONFIG_FILES = (
    "pytest.toml",
    ".pytest.toml",
    "pytest.ini",
    ".pytest.ini",
    "pyproject.toml",
    "tox.ini",
    "setup.cfg",
)


def pytest_pythonpath(name: str, source: bytes) -> list[Any] | None:
    """The ``pythonpath`` entries of the config file ``name`` holding ``source``; ``None`` when pytest passes it over.

    A file that holds a pytest section is pytest's configuration whether or
    not it names ``pythonpath``, and so are ``pytest.ini``, ``.pytest.ini``,
    ``pytest.toml`` and ``.pytest.toml`` with none. A file pytest would stop
    on (unparsable, not UTF-8, ``[pytest]`` in ``setup.cfg``, both pyproject
    styles at once) is also where the search ends, with no entries: nothing
    is resolved through a configuration pytest refuses. Entries are
    unchecked; the caller keeps the safe project-relative ones.
    """
    try:
        text = source.decode("utf-8")
    except UnicodeDecodeError:
        return []
    if name.endswith(".toml"):
        return _from_toml(name, text)
    return _from_ini(name, text)


def _from_toml(name: str, text: str) -> list[Any] | None:
    try:
        data = tomllib.loads(text)
    except tomllib.TOMLDecodeError:
        return []
    if name != "pyproject.toml":
        table = data.get("pytest")
        return _native(table.get("pythonpath")) if isinstance(table, dict) else []
    tool = data.get("tool")
    tool_pytest = tool.get("pytest") if isinstance(tool, dict) else None
    if not isinstance(tool_pytest, dict):
        return None
    # pytest 9's native table ``[tool.pytest]`` holds typed values; the
    # older ``[tool.pytest.ini_options]`` holds INI-style ones. pytest
    # refuses a file with both.
    native = {key: value for key, value in tool_pytest.items() if key != "ini_options"}
    ini_options = tool_pytest.get("ini_options")
    if native and ini_options:
        return []
    if native:
        return _native(native.get("pythonpath"))
    if ini_options is None:
        return None
    value = ini_options.get("pythonpath") if isinstance(ini_options, dict) else None
    if isinstance(value, str):
        return _ini_paths(value)
    return value if isinstance(value, list) else []


def _native(value: Any) -> list[Any]:
    """A TOML-mode ``pythonpath``: pytest takes only a list of strings."""
    if isinstance(value, list) and all(isinstance(item, str) for item in value):
        return value
    return []


def _from_ini(name: str, text: str) -> list[Any] | None:
    # No interpolation (``%(here)s`` is text to pytest), and no DEFAULT
    # section whose keys would leak into ``[pytest]``: an empty name is one
    # no section header can spell.
    parser = configparser.RawConfigParser(interpolation=None, default_section="")
    # Keys as written, as pytest's ``iniconfig`` keeps them, so ``PythonPath`` is no option.
    parser.optionxform = str  # type: ignore[assignment,method-assign]
    try:
        parser.read_string(text, name)
    except configparser.Error:
        return []
    section = "tool:pytest" if name == "setup.cfg" else "pytest"
    if not parser.has_section(section):
        if name == "setup.cfg" and parser.has_section("pytest"):
            return []
        return [] if name in ("pytest.ini", ".pytest.ini") else None
    value = parser.get(section, "pythonpath", fallback="")
    return _ini_paths(value)


def _ini_paths(value: str) -> list[str]:
    """An INI-mode ``pythonpath``, split as pytest splits it (``shlex.split``); none when pytest could not split it."""
    try:
        return shlex.split(value)
    except ValueError:
        return []
