"""The per-file fact accumulator: what a scan of one file collected, rendered deterministically.

Its own module so the framework enrichers and the collector that drives them
can both take it without importing each other.
"""

import ast
import codecs
import io
import re
import tokenize
from array import array
from typing import Any

from .ast_helpers import evidence


class PythonFactAccumulator:
    """Store and deterministically render facts collected for one Python file."""

    def __init__(self, relative: str) -> None:
        self.relative = relative
        self.nodes: dict[str, dict[str, Any]] = {}
        # One entry per site: the core collapses repeated edges.
        self.edges: list[dict[str, Any]] = []
        self.diagnostics: list[dict[str, Any]] = []

        self.line_starts: array[int] = array("L")
        self.legacy_ends: dict[int, int] | None = None

    def locate_calls(self, source: bytes, tree: ast.Module) -> None:
        """AST columns count UTF-8 bytes, excluding a BOM. Keep raw newline widths."""
        # detect_encoding requires UTF-8 comments even when ast.parse accepts
        # a non-ASCII comment declaring another encoding. Sanitize just the
        # two possible cookie lines, keeping the ASCII cookie and any BOM.
        header = b"\n".join(re.split(rb"\r\n?|\n", source, maxsplit=2)[:2])
        try:
            readable = header.decode(errors="replace").encode()
            encoding, _ = tokenize.detect_encoding(io.BytesIO(readable).readline)
            utf8 = encoding in ("utf-8", "utf-8-sig")
            text = source if utf8 else source.decode(encoding).encode()
        except (SyntaxError, UnicodeError, LookupError):
            # Offsets are optional. Keep all parsed facts without them.
            return
        self.line_starts.append(3 if source.startswith(codecs.BOM_UTF8) else 0)
        self.line_starts.extend(match.end() for match in re.finditer(rb"\r\n?|\n", text))
        if utf8:
            return

        # A coding cookie can change column widths. Translate only actual
        # calls, in source order. Stop if the next segment cannot round-trip.
        ends = {
            self.line_starts[node.end_lineno - 1] + node.end_col_offset
            for node in ast.walk(tree)
            if isinstance(node, ast.Call) and node.end_lineno and node.end_col_offset
        }
        self.legacy_ends = {}
        previous = offset = 0
        for end in sorted(ends):
            try:
                part = text[previous:end].decode().encode(encoding)
            except UnicodeError:
                return
            if not source.startswith(part, offset):
                return
            offset += len(part)
            self.legacy_ends[end] = offset - 1
            previous = end

    def call_end(self, node: ast.Call) -> int | None:
        """Inclusive byte position of a real call's final token, when located."""
        line, column = node.end_lineno, node.end_col_offset
        if not line or not column or line > len(self.line_starts):
            return None
        end = self.line_starts[line - 1] + column
        return self.legacy_ends.get(end) if self.legacy_ends is not None else end - 1

    def add_node(
        self,
        local_id: str,
        kind: str,
        canonical: str,
        display: str,
        node: ast.AST,
        attributes: dict[str, Any] | None = None,
        origin: str = "ast",
    ) -> None:
        self.nodes.setdefault(
            local_id,
            {
                "local_id": local_id,
                "kind": kind,
                "canonical_name": canonical,
                "display_name": display,
                "origin": origin,
                "confidence": "certain",
                "evidence": evidence(self.relative, node),
                "attributes": attributes or {},
            },
        )

    def add_edge(
        self,
        kind: str,
        source: str,
        target: str,
        node: ast.AST,
        attributes: dict[str, Any] | None = None,
        origin: str = "ast",
        confidence: str = "certain",
    ) -> None:
        if kind == "calls" and isinstance(node, ast.Call) and (end := self.call_end(node)) is not None:
            attributes = {**(attributes or {}), "_call_end": end}
        self.edges.append(
            {
                "kind": kind,
                "source": source,
                "target": target,
                "origin": origin,
                "confidence": confidence,
                "evidence": evidence(self.relative, node),
                "attributes": attributes or {},
            }
        )

    def add_diagnostic(self, code: str, message: str, node: ast.AST) -> None:
        self.diagnostics.append(
            {"severity": "warning", "code": code, "message": message, "evidence": evidence(self.relative, node)}
        )

    def result(self) -> dict[str, Any]:
        return {
            "owner_key": f"knossos.python:file:{self.relative}",
            "nodes": sorted(self.nodes.values(), key=lambda item: item["local_id"]),
            "edges": sorted(
                self.edges,
                key=lambda item: (item["kind"], item["source"], item["target"], item["evidence"]["start_line"]),
            ),
            "diagnostics": self.diagnostics,
        }
