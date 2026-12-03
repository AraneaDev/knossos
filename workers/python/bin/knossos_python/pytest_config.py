"""pytest's ``pythonpath`` and ``python_files``, read from one config file as pytest reads it.

pytest looks for its configuration in a directory's ``pytest.toml``,
``.pytest.toml``, ``pytest.ini``, ``.pytest.ini``, ``pyproject.toml``,
``tox.ini`` and ``setup.cfg``, in that order, and the first file holding a
pytest section is the configuration: the later ones are not read
(``_pytest/config/findpaths.py``, ``CONFIG_LOADERS_BY_NAME`` and
``locate_config``, pytest 9.2). :func:`pytest_settings` answers for one
file; the caller walks the order. Only the root directory is modelled:
rootdir discovery from the invocation's arguments is not.
"""

import configparser
import fnmatch
import shlex
import tomllib
from pathlib import PurePosixPath
from typing import Any, NamedTuple, TypeGuard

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

# pytest's own ``python_files`` (``_pytest/python.py``, ``pytest_addoption``, pytest 9.2).
DEFAULT_PYTHON_FILES = ("test_*.py", "*_test.py")


class PytestSettings(NamedTuple):
    """What one pytest configuration says about module resolution."""

    # The ``pythonpath`` entries, unchecked; the caller keeps the safe project-relative ones.
    pythonpath: list[Any]
    # The ``python_files`` glob patterns the configuration declares; ``None``
    # when it declares none pytest would run with (absent, or refused).
    python_files: tuple[str, ...] | None = None

    @property
    def patterns(self) -> tuple[str, ...]:
        """The patterns that decide which modules pytest collects: the declared ones, else pytest's defaults."""
        return DEFAULT_PYTHON_FILES if self.python_files is None else self.python_files


# A configuration that declares nothing: no file, or one pytest would refuse.
NO_SETTINGS = PytestSettings([])


def pytest_settings(name: str, source: bytes) -> PytestSettings | None:
    """The settings of the config file ``name`` holding ``source``; ``None`` when pytest passes it over.

    A file that holds a pytest section is pytest's configuration whether or
    not it names either setting, and so are ``pytest.ini``, ``.pytest.ini``,
    ``pytest.toml`` and ``.pytest.toml`` with none. A file pytest would stop
    on (unparsable, not UTF-8, ``[pytest]`` in ``setup.cfg``, both pyproject
    styles at once) is also where the search ends, declaring nothing
    (:data:`NO_SETTINGS`): nothing is resolved through a configuration
    pytest refuses. A single setting pytest refuses (a ``python_files`` that
    ``shlex`` cannot split, a string where TOML mode wants a list, a list
    holding a non-string) is treated the same way: it declares nothing, so
    ``pythonpath`` adds no directory and ``python_files`` leaves pytest's
    defaults (:attr:`PytestSettings.patterns`).
    """
    try:
        text = source.decode("utf-8")
    except UnicodeDecodeError:
        return NO_SETTINGS
    if name.endswith(".toml"):
        return _from_toml(name, text)
    return _from_ini(name, text)


def is_test_module(relative: str, patterns: tuple[str, ...] = DEFAULT_PYTHON_FILES) -> bool:
    """Whether pytest collects the project module at ``relative`` under the ``python_files`` ``patterns``.

    As ``pytest_collect_file`` and ``path_matches_patterns`` in
    ``_pytest/python.py`` decide it, through ``fnmatch_ex`` in
    ``_pytest/pathlib.py`` (pytest 9.2): only a ``.py`` file, and one
    pattern matching. A pattern without a ``/`` matches the file's name; one
    with a ``/`` matches the whole path, which pytest holds absolute and
    matches against ``*/`` and the pattern, so here ``/`` and the project
    path are matched against ``*/`` and the pattern. That is narrower than
    pytest wherever the pattern reaches above the root: one naming the
    root's own directory or an absolute path, and one whose leading ``*/``
    segments a root file only matches through the root's ancestors (``*/*/check_*.py``
    against ``check_a.py`` at the root). Those match nothing here, so no
    module is taken for a test on a guess. Matching is case-sensitive, as on POSIX. A file
    named on pytest's command line is collected whatever its name; that is
    not modelled.
    """
    path = PurePosixPath(relative)
    if path.suffix != ".py":
        return False
    for pattern in patterns:
        if "/" not in pattern:
            if fnmatch.fnmatchcase(path.name, pattern):
                return True
        elif not pattern.startswith("/") and fnmatch.fnmatchcase(f"/{path.as_posix()}", f"*/{pattern}"):
            return True
    return False


def _from_toml(name: str, text: str) -> PytestSettings | None:
    try:
        data = tomllib.loads(text)
    except tomllib.TOMLDecodeError:
        return NO_SETTINGS
    if name != "pyproject.toml":
        table = data.get("pytest")
        return _native(table) if isinstance(table, dict) else NO_SETTINGS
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
        return NO_SETTINGS
    if native:
        return _native(native)
    if ini_options is None:
        return None
    return _ini_mode(ini_options if isinstance(ini_options, dict) else {})


def _native(table: dict[str, Any]) -> PytestSettings:
    """A TOML-mode table: pytest takes only a list of strings for either setting."""
    pythonpath = table.get("pythonpath")
    python_files = table.get("python_files")
    return PytestSettings(
        pythonpath if _strings(pythonpath) else [],
        tuple(python_files) if _strings(python_files) else None,
    )


def _ini_mode(options: dict[str, Any]) -> PytestSettings:
    """An INI-mode table (``[tool.pytest.ini_options]``): a string is split as in an INI file, a list taken as is."""
    pythonpath = options.get("pythonpath")
    if isinstance(pythonpath, str):
        paths = _ini_args(pythonpath) or []
    else:
        paths = pythonpath if isinstance(pythonpath, list) else []
    return PytestSettings(paths, _python_files(options.get("python_files")))


def _python_files(value: Any) -> tuple[str, ...] | None:
    """INI-mode ``python_files``; ``None`` when it is absent or pytest would refuse it.

    pytest turns any value of ``[tool.pytest.ini_options]`` that is no list
    into its string (``make_scalar`` in ``_pytest/config/findpaths.py``,
    pytest 9.2), so ``python_files = 3`` is the pattern ``3``, which no
    ``.py`` file matches.
    """
    if value is None:
        return None
    patterns = value if isinstance(value, list) else _ini_args(str(value))
    return tuple(patterns) if _strings(patterns) else None


def _strings(value: Any) -> TypeGuard[list[str]]:
    return isinstance(value, list) and all(isinstance(item, str) for item in value)


def _from_ini(name: str, text: str) -> PytestSettings | None:
    # No interpolation (``%(here)s`` is text to pytest), and no DEFAULT
    # section whose keys would leak into ``[pytest]``: an empty name is one
    # no section header can spell.
    parser = configparser.RawConfigParser(interpolation=None, default_section="")
    # Keys as written, as pytest's ``iniconfig`` keeps them, so ``PythonPath`` is no option.
    parser.optionxform = str  # type: ignore[assignment,method-assign]
    try:
        parser.read_string(text, name)
    except configparser.Error:
        return NO_SETTINGS
    section = "tool:pytest" if name == "setup.cfg" else "pytest"
    if not parser.has_section(section):
        if name == "setup.cfg" and parser.has_section("pytest"):
            return NO_SETTINGS
        return NO_SETTINGS if name in ("pytest.ini", ".pytest.ini") else None
    return _ini_mode(dict(parser.items(section)))


def _ini_args(value: str) -> list[str] | None:
    """An INI-mode value of pytest's ``args`` and ``paths`` types, split as pytest splits it (``shlex.split``).

    ``None`` when pytest could not split it.
    """
    try:
        return shlex.split(value)
    except ValueError:
        return None
