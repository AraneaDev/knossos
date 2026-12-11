"""mypy's ``mypy_path``, read from one config file as mypy reads it.

mypy looks in a directory's ``mypy.ini``, ``.mypy.ini``, ``pyproject.toml``
and ``setup.cfg``, in that order, and the first file holding a mypy section is
the configuration (``mypy/defaults.py``, ``CONFIG_NAMES``). ``mypy_path`` is a
list of directories, separated by commas or colons in an ini file, a string or
an array in ``pyproject.toml``; ``$MYPY_CONFIG_FILE_DIR`` names the directory
of the config file, which is what a relative entry is taken against here.
"""

import configparser
import re
import tomllib
from typing import Any

MYPY_CONFIG_FILES = ("mypy.ini", ".mypy.ini", "pyproject.toml", "setup.cfg")

CONFIG_DIR = "$MYPY_CONFIG_FILE_DIR"


def mypy_path(name: str, source: bytes) -> list[str] | None:
    """The ``mypy_path`` entries of the config file ``name``; ``None`` when it holds no mypy section."""
    try:
        text = source.decode("utf-8")
    except UnicodeDecodeError:
        return [] if name in ("mypy.ini", ".mypy.ini") else None
    if name == "pyproject.toml":
        try:
            data = tomllib.loads(text)
        except tomllib.TOMLDecodeError:
            return None
        tool = data.get("tool")
        mypy = tool.get("mypy") if isinstance(tool, dict) else None
        if not isinstance(mypy, dict):
            return None
        return _entries(mypy.get("mypy_path"))
    parser = configparser.RawConfigParser(interpolation=None, default_section="")
    try:
        parser.read_string(text, name)
    except configparser.Error:
        return []
    if not parser.has_section("mypy"):
        return [] if name in ("mypy.ini", ".mypy.ini") else None
    return _entries(parser.get("mypy", "mypy_path", fallback=None))


def _entries(value: Any) -> list[str]:
    if isinstance(value, str):
        items: list[Any] = re.split(r"[,:]", value)
    elif isinstance(value, list):
        items = value
    else:
        return []
    entries = []
    for item in items:
        if not isinstance(item, str) or not item.strip():
            continue
        entry = item.strip()
        if entry == CONFIG_DIR:
            entry = "."
        elif entry.startswith(CONFIG_DIR + "/"):
            entry = entry[len(CONFIG_DIR) + 1 :]
        entries.append(entry)
    return entries
