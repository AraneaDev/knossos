"""What the ``conftest.py`` files over a test module give it for module resolution.

pytest imports every ``conftest.py`` from the root down to a test module's
directory before the module itself. Two things a conftest does there change
what the test's names resolve to: a fixture that loads a project file by path
hands the test that module (:func:`path_loading_fixtures`), and a
``sys.path`` edit makes another directory's modules importable by their bare
names (:func:`sys_path_directories`). Each conftest is read once per request,
and what reading it cost is named as read by whatever asks each time.
"""

from __future__ import annotations

import ast
import hashlib
from pathlib import PurePosixPath
from typing import TYPE_CHECKING, NamedTuple

from .fixtures import path_loading_fixtures
from .safe_io import read_bounded, walk_path
from .sys_paths import sys_path_directories

if TYPE_CHECKING:
    from .module_index import ProjectModuleIndex


class Conftest(NamedTuple):
    """What one ``conftest.py`` gives the tests below it, as far as module resolution goes."""

    # Its fixtures that load a project file by path, with the module each loads.
    fixtures: dict[str, str]
    # The project directories its ``sys.path`` edits add, in order.
    path_directories: list[PurePosixPath]


NO_CONFTEST = Conftest({}, [])


def is_test_module(relative: str) -> bool:
    """Whether pytest's default ``python_files`` collect the module at ``relative``: ``test_*.py``, ``*_test.py``."""
    path = PurePosixPath(relative)
    return path.suffix == ".py" and (path.stem.startswith("test_") or path.stem.endswith("_test"))


class ConftestIndex:
    """The conftests of one request's index, each read once (:class:`Conftest`)."""

    def __init__(self, index: ProjectModuleIndex) -> None:
        self.index = index
        # Each conftest.py looked for, by its project-relative path, and what reading it cost.
        self._read: dict[str, tuple[Conftest, set[str]]] = {}

    def path_loaded_fixtures(self, relative: str) -> dict[str, str]:
        """The fixtures a test module at ``relative`` can take that load a project file by path, with its module.

        pytest hands a test the fixtures of every ``conftest.py`` from the root
        down to the test's own directory, the nearest one winning
        (:func:`path_loading_fixtures` reads each). Every conftest looked for
        is recorded as read by the open scope, found or not.
        """
        directory = PurePosixPath(relative).parent
        fixtures: dict[str, str] = {}
        for folder in reversed([directory, *directory.parents]):
            fixtures.update(self._conftest((folder / "conftest.py").as_posix()).fixtures)
        return fixtures

    def path_directories(self, relative: str) -> list[PurePosixPath]:
        """The directories the ``conftest.py`` files over the test module at ``relative`` put on ``sys.path``.

        pytest imports every conftest from the root down to a test module's
        directory before the module itself, so what their ``sys.path.insert``
        and ``append`` calls add (:func:`sys_path_directories`, only
        ``__file__``-relative directories) is on the path for its imports. The
        nearest conftest's come first, each in its own order. Only a module
        pytest collects (``test_*.py``, ``*_test.py``) is governed: any other
        gets none, and so does a conftest itself. Every conftest looked for is
        recorded as read by the open scope, found or not.
        """
        if not is_test_module(relative):
            return []
        directory = PurePosixPath(relative).parent
        found: list[PurePosixPath] = []
        for folder in [directory, *directory.parents]:
            for added in self._conftest((folder / "conftest.py").as_posix()).path_directories:
                if added not in found:
                    found.append(added)
        return found

    def module(self, relative: str, module: str) -> str | None:
        """How to spell the module an absolute import in the test module at ``relative`` finds on its conftests' path.

        Searched in :meth:`path_directories` order, the first directory holding it winning.
        """
        for directory in self.path_directories(relative):
            found = self.index.layout.module_in_directory(directory, module)
            if found is not None:
                return found
        return None

    def _conftest(self, relative: str) -> Conftest:
        """What the conftest at ``relative`` gives its tests, memoised; its reads are named each time."""
        cached = self._read.get(relative)
        if cached is None:
            self.index.open_scope()
            try:
                conftest = self._parse(relative)
            finally:
                keys = self.index.close_scope()
            cached = (conftest, keys)
            self._read[relative] = cached
        self.index._note(cached[1])
        return cached[0]

    def _parse(self, relative: str) -> Conftest:
        """Read the conftest at ``relative``, recording probe and read, for its path-loading fixtures and path edits."""
        path = self.index.root / relative
        if not self.index.layout.is_project_file(path, hash_found=False):
            return NO_CONFTEST
        walked = walk_path(path)
        location = self.index._in_root_file(walked)
        try:
            source = None if location is None else read_bounded(location, self.index.max_bytes)
        except OSError:
            source = None
        if source is None or len(source) > self.index.max_bytes:
            self.index._record_walk(walked, None)
            return NO_CONFTEST
        self.index._record_walk(walked, hashlib.sha256(source).hexdigest())
        try:
            tree = ast.parse(source)
        except (SyntaxError, ValueError, RecursionError):
            return NO_CONFTEST
        modules: dict[str, str] = {}
        for name, loaded in path_loading_fixtures(tree, PurePosixPath(relative)).items():
            if loaded.suffix == ".py" and self.index.layout.is_project_file(self.index.root / loaded):
                modules[name] = self.index.layout.module_for(loaded.as_posix())
        return Conftest(modules, sys_path_directories(tree, relative))
