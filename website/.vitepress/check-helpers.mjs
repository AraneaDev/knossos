// The pure helpers of website/check.mjs: what it reads out of a built site.
import fs from "node:fs";
import path from "node:path";

/** The built file of a page's Markdown source. */
export function builtFile(dist, page) {
    if (page === "README.md") {
        return path.join(dist, "all-pages.html");
    }
    return path.join(dist, page.replace(/\.md$/, ".html"));
}

/** Markdown outside fenced code. */
export function prose(source) {
    return source.replace(/^(`{3,}|~{3,})[^\n]*\n[\s\S]*?^\1[ \t]*$/gm, "");
}

/** Every built page under dist, found by walking it; the assets directory is skipped. */
export function htmlFilesUnder(dist) {
    const files = [];
    (function walk(directory) {
        for (const entry of fs.readdirSync(directory, {
            withFileTypes: true,
        })) {
            const full = path.join(directory, entry.name);
            if (entry.isDirectory()) {
                if (path.relative(dist, full) !== "assets") {
                    walk(full);
                }
            } else if (entry.name.endsWith(".html")) {
                files.push(full);
            }
        }
    })(dist);
    return files;
}

/** A function giving the element ids of a built file, read once per file. */
export function idIndex() {
    const ids = new Map();
    return (file) => {
        if (!ids.has(file)) {
            ids.set(
                file,
                new Set(
                    [
                        ...fs
                            .readFileSync(file, "utf8")
                            .matchAll(/\sid="([^"]+)"/g),
                    ].map((match) => match[1]),
                ),
            );
        }
        return ids.get(file);
    };
}

/** The text of an HTML attribute value. */
export function unescape(value) {
    return value
        .replace(/&quot;/g, '"')
        .replace(/&#39;/g, "'")
        .replace(/&lt;/g, "<")
        .replace(/&gt;/g, ">")
        .replace(/&amp;/g, "&");
}

/** The content of every `<meta key="name">` of a built page. */
export function metaOf(built, key, name) {
    return [
        ...built.matchAll(
            new RegExp(`<meta ${key}="${name}" content="([^"]*)">`, "g"),
        ),
    ].map((match) => unescape(match[1]));
}

/** The width and height a PNG's header gives, or null for anything else. */
export function pngSize(file) {
    const bytes = fs.readFileSync(file);
    if (bytes.toString("latin1", 1, 4) !== "PNG") {
        return null;
    }
    return { width: bytes.readUInt32BE(16), height: bytes.readUInt32BE(20) };
}
