/**
 * Owns deterministic node de-duplication and the edge list for a single source
 * file. Edges are reported once per site: the core collapses repeated edges
 * (see docs/reference/scanner-protocol-v1.md, "Repeated edges").
 *
 * A component's virtual source can end in declarations its framework implies
 * (SvelteKit's `$props`, a generic component's type parameters, Astro's
 * global), typed like the component's own code but written nowhere in it.
 * `own.end` is the offset where the file's own text ends: a node declared past
 * it is no fact of the file, an edge to one is dropped, an edge from one is
 * the module's (`own.moduleId`), and every evidence line stays within the
 * file's own lines.
 */

import ts from "typescript";
import { componentSources, sourceCoordinates } from "./source-caches.js";

export class FactAccumulator {
    constructor(sourceFile, relative, evidence, own = {}) {
        this.sourceFile = sourceFile;
        this.relative = relative;
        this.evidence = evidence;
        this.nodesById = new Map();
        this.edgeList = [];
        this.callEnds = [];
        this.ownEnd = own.end ?? Infinity;
        this.moduleId = own.moduleId;
        this.lastLine =
            own.end === undefined
                ? Infinity
                : sourceFile.getLineAndCharacterOfPosition(own.end).line + 1;
        // The ids of the declarations past the file's own text.
        this.appended = new Set();
    }

    /**
     * The accumulator for `sourceFile`, bounded to a component's own text
     * when the file is one, with past-the-end edges given to `moduleId`.
     */
    static forSource(sourceFile, relative, evidence, moduleId) {
        const end = componentSources.get(sourceFile)?.sourceLength;
        return new FactAccumulator(
            sourceFile,
            relative,
            evidence,
            end === undefined ? {} : { end, moduleId },
        );
    }

    get nodes() {
        return [...this.nodesById.values()];
    }

    /** Resolve calls in source order so even nested sites share one pass over the text. */
    resolveCallEnds() {
        const original = sourceCoordinates.get(this.sourceFile);
        if (!original || !this.callEnds.length) return;
        const { text, utf16, prefix } = original;
        let bytes = prefix;
        let previous = 0;
        for (const { end, attributes } of this.callEnds.sort(
            (a, b) => a.end - b.end,
        )) {
            bytes += utf16
                ? 2 * (end - previous)
                : Buffer.byteLength(text.slice(previous, end));
            attributes._call_end = bytes - 1;
            previous = end;
        }
        this.callEnds.length = 0;
    }

    get edges() {
        this.resolveCallEnds();
        return this.edgeList.filter((edge) => !this.appended.has(edge.target));
    }

    /** Where a syntax node stands, never past the file's own last line. */
    located(node) {
        const location = this.evidence(this.sourceFile, this.relative, node);
        if (this.lastLine === Infinity) return location;
        return {
            ...location,
            start_line: Math.min(location.start_line, this.lastLine),
            end_line: Math.min(location.end_line, this.lastLine),
        };
    }

    /**
     * Add a node unless one has its id; false when it is a declaration past
     * the file's own text, which is no fact.
     */
    addNode(
        id,
        kind,
        canonicalName,
        displayName,
        node,
        attributes = {},
        origin = "ast",
    ) {
        const existing = this.nodesById.get(id);
        if (existing !== undefined) {
            // A second declaration under one id is an overload (or a merged
            // declaration): the kept node carries only the first signature,
            // so it says that it is not the whole story.
            if (
                existing.attributes.signature !== undefined &&
                attributes.signature !== undefined
            ) {
                existing.attributes.overloaded = true;
            }
            return true;
        }
        // The module itself starts past its own text when that text is blank.
        if (
            this.ownEnd !== Infinity &&
            node !== this.sourceFile &&
            node.getStart(this.sourceFile) >= this.ownEnd
        ) {
            this.appended.add(id);
            return false;
        }
        this.nodesById.set(id, {
            local_id: id,
            kind,
            canonical_name: canonicalName,
            display_name: displayName,
            origin,
            confidence: "certain",
            evidence: this.located(node),
            attributes,
        });
        return true;
    }

    /** One attribute of a kept node; undefined when no node has the id or it has no such attribute. */
    attribute(id, key) {
        return this.nodesById.get(id)?.attributes[key];
    }

    /**
     * Set one attribute of a kept node, as a later pass of the file learns
     * it (the test a double was made in); false when no node has the id.
     */
    setAttribute(id, key, value) {
        const fact = this.nodesById.get(id);
        if (fact === undefined) return false;
        fact.attributes[key] = value;
        return true;
    }

    addEdge(
        kind,
        source,
        target,
        node,
        attributes = {},
        origin = "ast",
        confidence = "certain",
    ) {
        const location = this.located(node);
        if (this.appended.has(source)) source = this.moduleId;
        // An inferred builder edge can point at a declaration, and a
        // component can append synthetic syntax beyond the original file.
        if (
            ((kind === "calls" && ts.isCallExpression(node)) ||
                (kind === "constructs" && ts.isNewExpression(node))) &&
            node.end > 0 &&
            node.end <= this.ownEnd &&
            node.getSourceFile() === this.sourceFile
        ) {
            attributes = { ...attributes };
            this.callEnds.push({ end: node.end, attributes });
        }
        this.edgeList.push({
            kind,
            source,
            target,
            origin,
            confidence,
            evidence: location,
            attributes,
        });
    }
}
