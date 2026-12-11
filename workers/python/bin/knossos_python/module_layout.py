"""Module naming: the project's source roots, and the file and id an import of a module finds."""

import hashlib
import sys
import tomllib
from pathlib import Path, PurePosixPath
from typing import Any, Literal

from .exclusions import RESOLUTION_ALLOWED_EXCLUDED, Exclusions
from .mypy_config import MYPY_CONFIG_FILES, mypy_path
from .pytest_config import (
    DEFAULT_PYTHON_FILES,
    NO_SETTINGS,
    PYTEST_CONFIG_FILES,
    PytestSettings,
    is_test_module,
    pytest_settings,
)
from .reads import ReadRecorder
from .safe_io import S_IFMT, S_IFREG, UnreadableInput, names_python_in_shebang, read_bounded, walk_path

# ``sys.stdlib_module_names`` exists from Python 3.10; an older interpreter
# resolves no script-directory imports rather than risk shadowing the stdlib.
STDLIB_MODULE_NAMES: frozenset[str] = frozenset(getattr(sys, "stdlib_module_names", ()))
# Opens the path that qualifies the id of a file another file's id shadows:
# ``utils.<src/utils.py>``. No dotted import name contains it.
QUALIFIED = ".<"


def module_name(relative: str, strip: int = 0) -> str:
    path = PurePosixPath(relative)
    parts = list(path.with_suffix("").parts)[strip:]
    if parts and parts[-1] == "__init__":
        parts.pop()
    return ".".join(parts) or "__root__"


def _table(data: Any, key: str) -> dict[str, Any]:
    """The table ``data[key]``, or an empty one when either is not a table."""
    value = data.get(key) if isinstance(data, dict) else None
    return value if isinstance(value, dict) else {}


def _list(data: dict[str, Any], key: str) -> list[Any]:
    """The array ``data[key]``, or an empty one when it is not an array."""
    value = data.get(key)
    return value if isinstance(value, list) else []


def _project_directory(value: Any, base: tuple[str, ...] = ()) -> tuple[str, ...] | None:
    """A configuration's directory, relative to ``base``, as project-relative segments.

    ``None`` for the root itself or an unsafe path. At the root a path may not
    climb at all; below it, ``..`` may climb as far as the root, so a nested
    project's ``pythonpath = ["../shared"]`` names a sibling directory.
    """
    # Discovery cannot name a path with a control character, so a probe below
    # one would be a read of no known file.
    if not isinstance(value, str) or "\\" in value or any(ord(c) < 32 or ord(c) == 127 for c in value):
        return None
    path = PurePosixPath(value)
    parts = tuple(part for part in path.parts if part != ".")
    if path.is_absolute() or (not base and ".." in parts):
        return None
    resolved = list(base)
    for part in parts:
        if part != "..":
            resolved.append(part)
        elif not resolved:
            return None
        else:
            resolved.pop()
    return tuple(resolved) or None


class ModuleLayout:
    """Where the project's modules live and what each is named, as an import resolves it.

    Every probe and read deciding that is recorded by ``recorder``, the
    index whose reads they are (:class:`ReadRecorder`).
    """

    def __init__(
        self, recorder: ReadRecorder, exclusions: Exclusions, source_files: frozenset[str] | None = None
    ) -> None:
        self._recorder = recorder
        # Every discovered Python file, when the request lists them: their
        # directories are where a nested project's configuration is looked for.
        self._source_files = source_files
        self.root = recorder.root
        self.max_bytes = recorder.max_bytes
        self.exclusions = exclusions
        self._prefixes: list[tuple[str, ...]] | None = None
        # pytest's configuration at the root, read with the source roots.
        self._pytest = NO_SETTINGS
        # The import that found each path-qualified module, which is how its declarations are read.
        self._spellings: dict[str, str] = {}
        # What each module_file probe found, with the keys its probes read (see module_file).
        self._found: dict[tuple[str, bool], tuple[Path | None, frozenset[str]]] = {}
        # The location and id of the file each import found (see canonical_module).
        self._named: dict[str, tuple[str, str]] = {}

    @property
    def prefixes(self) -> list[tuple[str, ...]]:
        """The source roots, detected on first use.

        Detecting them probes the tree, and those probes are recorded, so a
        request that resolves nothing, such as one whose every file was
        refused, reports no reads it did not need. They decide every file's
        module id and every import, so they are the request's shared reads,
        whichever file happened to ask first.
        """
        if self._prefixes is None:
            scopes, self._recorder._scopes = self._recorder._scopes, []
            try:
                self._prefixes = self._source_root_prefixes()
            finally:
                self._recorder._scopes = scopes
        return self._prefixes

    def environment(self) -> str:
        """The digest of the source roots, one per line in search order, the bare root as an empty line.

        A new top-level directory is a source root no import could have
        probed, so the core compares this with the digest a reused
        contribution was derived under instead.
        """
        listed = "\n".join("/".join(prefix) for prefix in self.prefixes)
        return hashlib.sha256(listed.encode("utf-8")).hexdigest()

    def _source_root_prefixes(self) -> list[tuple[str, ...]]:
        """The source roots: the bare root first, then ``src/`` and the pyproject's package directories, sorted.

        The other roots are the directories the build backends and pytest's
        ``pythonpath`` declare.

        ``src/`` is a source root when it is a directory and not a package
        (the src layout). Whether ``src/__init__.py`` is a file decides every
        module id below it, so that probe is recorded (:meth:`record_probe`).
        Any other top-level directory is an ordinary directory, a package or a
        namespace package below the bare root, so ``app/models/user.py`` is
        ``app.models.user``, the name an import of it spells. The pyproject's
        bytes are not recorded: the core's configuration hash covers every
        ``pyproject.toml``, so editing one rebuilds every Python file.
        """
        declared = self._declared_roots() | self._nested_roots()
        roots = {prefix for prefix in declared if not self.exclusions.excludes(prefix)}
        source = self.root / "src"
        if not self.exclusions.excludes(("src",)) and source.is_dir():
            marker = source / "__init__.py"
            present = marker.is_file()
            # Only the marker's absence is a read: deleting it is a layout
            # change the core rebuilds the whole language for, and an edit
            # of its bytes moves no source root.
            self._recorder.record_probe(walk_path(marker), present, hashed=False)
            if not present:
                roots.add(("src",))
        return [(), *sorted(roots)]

    def _declared_roots(self) -> set[tuple[str, ...]]:
        """The directories the project's ``pyproject.toml`` and pytest configuration say its modules live in.

        Read from setuptools (``packages.find.where``, the ``""`` entry of
        ``package-dir``), Poetry (``packages[].from``), Hatch (the parent of
        each wheel ``packages`` path) and PDM (``build.package-dir``), from
        mypy's ``mypy_path`` (:meth:`_mypy_path`), and from pytest's
        ``pythonpath`` (:meth:`_pytest_settings`). A file
        that is missing, excluded, outside the root, over the byte cap or
        unparsable declares none, and so does a path that is absolute or
        climbs out.
        """
        roots, self._pytest = self._declared_in(())
        return roots

    def _declared_in(self, directory: tuple[str, ...]) -> tuple[set[tuple[str, ...]], PytestSettings]:
        """The source roots ``directory``'s configuration declares, relative to it, and its pytest settings."""
        pyproject = self._config("pyproject.toml", directory)
        try:
            data = tomllib.loads(pyproject.decode("utf-8")) if pyproject else {}
        except (UnicodeDecodeError, tomllib.TOMLDecodeError):
            data = {}
        tool = _table(data, "tool")
        setuptools = _table(tool, "setuptools")
        declared: list[Any] = list(_list(_table(_table(setuptools, "packages"), "find"), "where"))
        declared.append(_table(setuptools, "package-dir").get(""))
        declared.extend(
            item.get("from") for item in _list(_table(tool, "poetry"), "packages") if isinstance(item, dict)
        )
        wheel = _table(_table(_table(_table(tool, "hatch"), "build"), "targets"), "wheel")
        declared.extend(
            PurePosixPath(item).parent.as_posix() for item in _list(wheel, "packages") if isinstance(item, str)
        )
        declared.append(_table(_table(tool, "pdm"), "build").get("package-dir"))
        declared.extend(self._mypy_path(directory, pyproject))
        settings = self._pytest_settings(pyproject, directory)
        declared.extend(settings.pythonpath)
        return {prefix for prefix in (_project_directory(item, directory) for item in declared) if prefix}, settings

    def _mypy_path(self, directory: tuple[str, ...], pyproject: bytes | Literal[False] | None) -> list[str]:
        """mypy's ``mypy_path`` in ``directory``: the first of its config files that holds a mypy section."""
        for name in MYPY_CONFIG_FILES:
            source = pyproject if name == "pyproject.toml" else self._config(name, directory)
            if source is False:
                continue
            if source is None:
                return []
            entries = mypy_path(name, source)
            if entries is not None:
                return entries
        return []

    def _nested_roots(self) -> set[tuple[str, ...]]:
        """The source roots of the Python projects below the root.

        A directory holding a ``pyproject.toml`` (or a ``setup.py``) is a
        project, and pytest, an editable install or a run from there puts it
        on the path: ``backend/core/x.py`` is imported as ``core.x``. So it is
        a source root, unless it is a package itself (an ``__init__.py``),
        when the root's import of it names it. What its configuration
        declares (setuptools, Poetry, Hatch, PDM, mypy, pytest's
        ``pythonpath``) is a source root as well, relative to it.

        Looked for in the directories of the discovered Python files, which
        the core lists; without that list no nested project is seen. A
        ``pyproject.toml`` that is not there is not recorded: the core's
        configuration hash covers every one, so creating one rebuilds every
        Python file anyway. The probes of what was found, the package marker
        and the configuration files read are recorded as the request's
        shared reads (:attr:`prefixes`).
        """
        if not self._source_files:
            return set()
        directories: set[tuple[str, ...]] = set()
        for relative in self._source_files:
            parts = PurePosixPath(relative).parts[:-1]
            for depth in range(1, len(parts) + 1):
                directories.add(parts[:depth])
        roots: set[tuple[str, ...]] = set()
        for directory in sorted(directories):
            if self.exclusions.excludes(directory):
                continue
            setup = "/".join((*directory, "setup.py")) in self._source_files
            if not setup and not self.root.joinpath(*directory, "pyproject.toml").is_file():
                continue
            declared = self._declared_in(directory)[0]
            if self.is_package_directory(PurePosixPath(*directory)):
                declared.discard(directory)
            else:
                declared.add(directory)
            roots |= declared
        return roots

    def is_test_module(self, relative: str) -> bool:
        """Whether pytest collects the module at ``relative``, under the root configuration's ``python_files``.

        Read with the source roots (:attr:`prefixes`), so the config files
        that decide it are the request's shared reads, as they are for
        ``pythonpath``. pytest's own patterns replace the defaults rather
        than adding to them (:func:`.pytest_config.is_test_module`).
        """
        _ = self.prefixes
        declared = self._pytest.python_files
        return is_test_module(relative, DEFAULT_PYTHON_FILES if declared is None else declared)

    def test_verdict(self, relative: str) -> bool | None:
        """Whether the file at ``relative`` is test code, when pytest's configuration declares ``python_files``.

        pytest's patterns then stand in for the test file names the core
        knows (``test_*.py``, ``*_test.py``, ``*.test.py``, ``*.spec.py``,
        ``*Test.py``): a file is test code when pytest collects it or when it
        lies in a test directory (``tests/`` and the others the core's
        ``TestModuleRule`` names), which holds test support whatever its
        name. ``None`` when no ``python_files`` is declared: the core's own
        path rule then decides, unchanged.
        """
        _ = self.prefixes
        if self._pytest.python_files is None:
            return None
        # Imported here: the test facts package imports the module index, which imports this module.
        from .test_facts.paths import in_test_directory

        return in_test_directory(relative) or is_test_module(relative, self._pytest.python_files)

    def is_test_code(self, relative: str) -> bool:
        """Whether the file at ``relative`` is test code: :meth:`test_verdict`, else the core's path rule."""
        verdict = self.test_verdict(relative)
        if verdict is not None:
            return verdict
        from .test_facts.paths import is_test_path

        return is_test_path(relative)

    def _pytest_settings(
        self, pyproject: bytes | Literal[False] | None, directory: tuple[str, ...] = ()
    ) -> PytestSettings:
        """pytest's configuration at the root: the settings of the first config file that holds its section.

        pytest tries its config files in a fixed order and reads only the
        first that holds its section (:mod:`.pytest_config`), so a later
        file's ``pythonpath`` or ``python_files`` is no setting of the run.
        Each file tried is probed (:meth:`_config`), and the search
        stops at the first that is there: a file pytest would read but this
        index may not (excluded, outside the root, over the cap) declares
        nothing, rather than letting a later file's settings stand in.
        ``pyproject`` is what :meth:`_config` already gave for
        ``pyproject.toml``.
        """
        for name in PYTEST_CONFIG_FILES:
            source = pyproject if name == "pyproject.toml" else self._config(name, directory)
            if source is False:
                continue
            if source is None:
                return NO_SETTINGS
            settings = pytest_settings(name, source)
            if settings is not None:
                return settings
        return NO_SETTINGS

    def _config(self, name: str, directory: tuple[str, ...] = ()) -> bytes | Literal[False] | None:
        """The bytes of ``directory``'s config file ``name``; ``False`` when no file is there, ``None`` when unreadable.

        The probe is recorded, hashed, as the request's shared read: a
        config file discovery leaves out (a gitignored one, or any pytest
        ini file, which is no unit) is covered by no configuration hash, and
        editing, creating or deleting it must still reach every file.
        """
        walked = walk_path(self.root.joinpath(*directory, name))
        location = self._recorder.in_root_file(walked)
        self._recorder.record_probe(walked, location is not None)
        if walked.kind != "file":
            return False
        if location is None or self.exclusions.excludes((*directory, name)):
            return None
        try:
            source = read_bounded(location, self.max_bytes)
        except OSError:
            return None
        return source if len(source) <= self.max_bytes else None

    def module_for(self, relative: str) -> str:
        parts = PurePosixPath(relative).parts
        best: tuple[str, ...] = ()
        for prefix in self.prefixes:
            if len(prefix) < len(parts) and parts[: len(prefix)] == prefix and len(prefix) > len(best):
                best = prefix
        return module_name(relative, len(best))

    def module_file(self, module: str, hash_found: bool = True) -> Path | None:
        """The file ``module`` resolves to, or ``None``; every candidate tried is recorded.

        A path-qualified id (:meth:`file_identity`) names a file no import
        spells, so nothing is probed for it. ``hash_found`` is whether a
        probe that finds a candidate hashes it (:meth:`is_project_file`).

        A request probes one module once: a repeat gives the first answer and
        names the keys those probes read as read again by whatever asks now,
        so every importer still records what decided its facts. One test file
        asks for the same module many times over, and each ask would stat
        every candidate under every source root again.
        """
        key = (module, hash_found)
        found = self._found.get(key)
        if found is not None:
            self._recorder.note(set(found[1]))
            return found[0]
        self._recorder.open_scope()
        try:
            path = self._probe_module_file(module, hash_found)
        finally:
            read = frozenset(self._recorder.close_scope())
            self._recorder.note(set(read))
        self._found[key] = (path, read)
        return path

    def _probe_module_file(self, module: str, hash_found: bool) -> Path | None:
        """Probe for the file ``module`` resolves to, as :meth:`module_file` describes."""
        parts = module.split(".")
        if not parts or "" in parts or QUALIFIED in module:
            return None
        for prefix in self.prefixes:
            base = self.root.joinpath(*prefix).joinpath(*parts)
            # Prefer the package (``mod/__init__.py``) over a same-named module
            # (``mod.py``) so a colliding pair resolves to a single stable id.
            for candidate in (base / "__init__.py", base.with_suffix(".py")):
                if self.is_project_file(candidate, hash_found):
                    return candidate
            # Then the suffixless file itself. Discovery admits an extensionless
            # script on its shebang, so such a file is scanned and its symbols
            # are emitted, but a name derived from it round-trips only to
            # ``<name>.py`` — which does not exist. Its own declarations were
            # therefore never found, every name inside it went unresolved, and
            # so a script's ``main()`` calling its ``check()`` produced no edge
            # and both read as unreferenced. Gated on the same shebang rule
            # discovery used, so ``import config`` cannot bind to a shell script
            # named ``config``.
            if self._is_python_script(base, hash_found):
                return base
            # Last, a stub with no module beside it: the declarations of an
            # extension module, which is all an importer can resolve against.
            for candidate in (base / "__init__.pyi", base.with_suffix(".pyi")):
                if self.is_project_file(candidate, hash_found):
                    return candidate
        return None

    def file_identity(self, relative: str, absolute: Path, found_as: str | None = None) -> tuple[str, str, Path | None]:
        """How the module file at ``relative`` is named: its location, its id, and the file its location finds.

        The location is :meth:`module_for`'s dotted name, which relative
        imports climb from. When an import of the location finds another file
        (a ``mod.py`` beside ``mod/__init__.py``, a module at the bare root and
        one in ``src/``, a stub beside its module), this file is named
        ``<location>.<relative>`` instead, so no two files share one id; the
        probes deciding that are recorded. A stub with no module beside it owns
        its location. A location no import finds names the file as it is, its
        own scan then declares nothing under it, and the owner returned is
        ``None``. ``found_as`` is a module whose import just found this file;
        when it is the location, the location is not probed again.
        """
        location = self.module_for(relative)
        owner = Path(absolute) if found_as == location else self.module_file(location)
        if owner is None or owner.resolve() == absolute.resolve():
            return location, location, owner
        return location, f"{location}{QUALIFIED}{relative}>", owner

    def canonical_module(self, module: str) -> str:
        """The id of the file an import of ``module`` finds, or ``module`` when it finds none.

        ``import src.shop.cart`` finds ``src/shop/cart.py``, whose id is
        ``shop.cart`` when ``src/`` is a source root, so the import names
        ``shop.cart``, as that file's own scan does.

        Every import of a module asks this, so the file's identity, which
        resolves two paths through the filesystem, is worked out once per
        request; a repeat names the same probes as read (:meth:`module_file`).
        """
        path = self.module_file(module)
        if path is None:
            return module
        named = self._named.get(module)
        if named is not None:
            # Answered before: name the location's probes again, as file_identity did.
            location, name = named
            if location != module:
                self.module_file(location)
            return name
        location, name, _ = self.file_identity(path.relative_to(self.root).as_posix(), path, module)
        self._named[module] = (location, name)
        if QUALIFIED in name:
            # Only an import spells a path-qualified module, so its declarations are found through that spelling.
            self._spellings.setdefault(name, module)
        return name

    def spelling(self, name: str) -> str | None:
        """The import that found the path-qualified module ``name``, if one did (:meth:`canonical_module`)."""
        return self._spellings.get(name)

    def script_sibling_module(self, importer: str, module: str) -> str | None:
        """How to spell the module an absolute import names in the importer's own directory, if one is there.

        Running ``python3 app/main.py`` puts ``app/`` first on ``sys.path``, so
        the script's bare ``import monitor`` loads ``app/monitor.py`` whether or
        not ``app/`` is a package, and pytest does the same for a test module
        in a directory that is no package. A module something else imports has
        no directory of its own on the path. A name the standard library owns
        is left alone, so a sibling ``json.py`` never captures ``import json``.
        """
        directory = PurePosixPath(importer).parent
        if not directory.parts:
            return None  # the bare root is already a source root
        return self.module_in_directory(directory, module)

    def module_in_directory(self, directory: PurePosixPath, module: str) -> str | None:
        """How to spell the module an absolute import names in the project directory ``directory``, if one is there.

        What :meth:`script_sibling_module` looks for in the importer's own
        directory, and what a ``sys.path`` entry the importer adds (see
        ``sys_path_directories``) makes importable from another.
        """
        parts = module.split(".")
        if not parts or "" in parts or parts[0] in STDLIB_MODULE_NAMES:
            return None
        base = self.root.joinpath(*directory.parts, *parts)
        for candidate in (
            base / "__init__.py",
            base.with_suffix(".py"),
            base / "__init__.pyi",
            base.with_suffix(".pyi"),
        ):
            if self.is_project_file(candidate):
                # Spelled from the bare root, which is searched first, so an import of it finds this very file.
                return module_name(candidate.relative_to(self.root).as_posix())
        return None

    def type_only_module(self, module: str) -> str | None:
        """How to spell the one project module a type-only import of ``module`` can mean, when no search finds it.

        A type checker's search path is often set where Knossos cannot read
        it: ``MYPYPATH=config/typing`` in a wrapper script, an editor's
        ``extraPaths``. An import under ``if TYPE_CHECKING:`` is only ever
        resolved there, so a module of that name in exactly one directory of
        the discovered Python files, a directory that is no package, is the
        one it names. Two such directories, a name the standard library owns,
        or no list of discovered files resolve nothing. The file found is
        recorded as read (:meth:`module_in_directory`); which other
        directories hold no such module is not, so a second one appearing is
        seen when the importer is next scanned.
        """
        if not self._source_files:
            return None
        parts = module.split(".")
        if "" in parts or parts[0] in STDLIB_MODULE_NAMES:
            return None
        tails = ("/".join(parts) + suffix for suffix in (".py", ".pyi", "/__init__.py", "/__init__.pyi"))
        endings = tuple(f"/{tail}" for tail in tails)
        directories: set[PurePosixPath] = set()
        for relative in self._source_files:
            if not relative.endswith(endings):
                continue
            # The directory the import would be searched from, less the module's own segments.
            path = PurePosixPath(relative)
            directory = path.parents[len(parts) - (0 if path.stem == "__init__" else 1)]
            if directory.parts and f"{directory.as_posix()}/__init__.py" not in self._source_files:
                directories.add(directory)
        if len(directories) != 1:
            return None
        return self.module_in_directory(directories.pop(), module)

    def is_package_directory(self, directory: PurePosixPath) -> bool:
        """Whether the project directory ``directory`` holds an ``__init__.py``; the probe is recorded."""
        marker = self.root.joinpath(*directory.parts, "__init__.py")
        present = marker.is_file()
        self._recorder.record_probe(walk_path(marker), present)
        return present

    def _is_python_script(self, path: Path, hash_found: bool = True) -> bool:
        """Whether a suffixless path is a project file whose shebang names Python.

        A file its shebang rules out was still decided by its bytes, so it
        is recorded by its hash, which an edit that makes it Python changes.
        """
        if path.suffix or not self.is_project_file(path, hash_found):
            return False
        try:
            named = names_python_in_shebang(path)
        except UnreadableInput:
            named = False
        if not named:
            self._recorder.record_probe(walk_path(path), True)
        return named

    def is_project_file(self, path: Path, hash_found: bool = True) -> bool:
        """Whether ``path`` is a module file this index may read.

        A candidate that is absent, not a regular file (a FIFO, say), or
        refused (it links out of the root, it is over the byte cap, or it
        cannot be examined) is left out of resolution, so every importer's facts are computed as if it did not
        exist; it is recorded as a failed read under the keys a read of it
        would go under. A stable layout never trips over that: discovery
        reports no absent path, symlink or over-cap file, and the core accepts
        a ``None`` at commit for an undiscovered path that is absent, not a
        regular file, reached through a link, or over the cap, while a
        discovered file that became one mid-scan fails verification. An
        accepted candidate is recorded as a probe that found it present,
        hashed unless ``hash_found`` is false: a caller that reads the file
        next records its hash itself.
        """
        # Discovery does not enter excluded directories, but import resolution
        # also tries candidates derived from dotted names. Reject those lexical
        # paths before statting them, so an import such as ``site.foo`` cannot
        # pull generated output back into the scan through the bare root prefix.
        try:
            parts = path.relative_to(self.root).parts
            allowed = [index for index, segment in enumerate(parts) if segment in RESOLUTION_ALLOWED_EXCLUDED]
            # Below a dependency tree its own layout governs, not the project's.
            governed = parts[: allowed[0]] if allowed else parts
            if governed and self.exclusions.excludes(governed):
                return False
        except ValueError:
            pass
        walked = walk_path(path)
        location = self._recorder.in_root_file(walked)
        try:
            status = None if location is None else location.stat()
            if status is not None and status.st_mode & S_IFMT == S_IFREG and status.st_size <= self.max_bytes:
                self._recorder.record_probe(walked, True, hash_found)
                return True
        except OSError:
            pass
        self._recorder._record_walk(walked, None)
        return False
