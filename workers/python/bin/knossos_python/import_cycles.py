"""Which modules being declared import each other, found while the module index follows their imports."""

import ast
from dataclasses import dataclass, field


@dataclass(eq=False)
class Declared:
    """One module file as the module index declares it.

    ``key`` is the spelling it is memoised under, ``name`` the id its symbols
    take and ``location`` the dotted name its relative imports climb from.
    """

    key: str
    tree: ast.Module
    name: str
    is_package: bool
    location: str
    declarations: dict[str, str] = field(default_factory=dict)
    # The project classes it imports by name, which its annotations may name too.
    imported: dict[str, str] = field(default_factory=dict)


class ImportCycles:
    """The strongly connected modules of the imports followed so far (Tarjan's algorithm).

    Declaring a module declares what it imports from, so the walk over the
    imports is the index's own recursion: it says which module it enters,
    reaches again and leaves. A module stays open until the first of its cycle
    is left, which is when every one of them is known.
    """

    def __init__(self) -> None:
        # The modules whose cycle is not complete yet, in the order they were entered.
        self._open: list[Declared] = []
        self._position: dict[str, int] = {}
        # The modules being declared now, each with the earliest open module it reaches.
        self._path: list[list[int]] = []

    def enter(self, module: Declared) -> None:
        """``module`` is about to follow its imports."""
        self._path.append([len(self._open)])
        self._position[module.key] = len(self._open)
        self._open.append(module)

    def reach(self, key: str) -> None:
        """The module being declared imports from ``key``, which was entered before."""
        if self._path and key in self._position:
            self._path[-1][0] = min(self._path[-1][0], self._position[key])

    def leave(self, module: Declared) -> list[Declared]:
        """The whole cycle, once its first module has followed its imports; empty while one is still open."""
        [earliest] = self._path.pop()
        position = self._position[module.key]
        if earliest < position:
            self._path[-1][0] = min(self._path[-1][0], earliest)
            return []
        return self._close(position)

    def abandon(self, module: Declared) -> list[Declared]:
        """``module`` failed: it and every module entered since that is still open."""
        self._path.pop()
        return self._close(self._position[module.key])

    def _close(self, position: int) -> list[Declared]:
        closed = self._open[position:]
        del self._open[position:]
        for module in closed:
            self._position.pop(module.key, None)
        return closed
