/**
 * What a config's program found for the files a later request of the same
 * scan names, kept so the program is type-checked once per scan rather than
 * once per request.
 *
 * Every request checks its programs whole before collecting a fact (see
 * program-diagnostics.js), and the core sends a large project in several
 * requests, each of which builds the same programs again. A checked program
 * is too large to keep until the next request: a project with five configs
 * over the same sources ran the worker out of its 2 GB heap holding them.
 * So while the program is checked, the facts of the files a later request
 * will name are collected too, from the same checker, and kept as plain
 * contributions. A later request still builds the program, so its reads are
 * recorded as before, and answers from what was kept when the program it
 * built is the one that was checked: the same options, root files, file
 * contents and module resolutions, under the same request.
 *
 * Which files a later request names comes from the core: `scan_files` lists
 * every file of the language the scan sends, in whichever batch. Without it
 * nothing is kept, and each request checks its programs again.
 */

import { createHash } from "node:crypto";
import { normalize } from "./project-paths.js";
import { parsedContentHashes } from "./source-caches.js";

export class CheckedAhead {
    /** Program key to what its last check kept: {fingerprint, files, callArguments}. */
    #programs = new Map();
    /** Digest of the request apart from its files, or null without `scan_files`. */
    #scan = null;
    #scanFiles = new Set();

    /**
     * Start a request: forget what was kept for another scan.
     *
     * Every request of a scan carries the same parameters apart from `files`,
     * so a request whose other parameters differ belongs to another scan, or
     * to a tree whose configs changed, and nothing kept applies to it.
     */
    beginRequest(params) {
        const scanFiles = Array.isArray(params.scan_files)
            ? params.scan_files
                  .filter((file) => typeof file === "string")
                  .map((file) => normalize(file))
            : [];
        const scan =
            scanFiles.length === 0
                ? null
                : digest(JSON.stringify({ ...params, files: null }));
        if (scan === this.#scan) return;
        this.#programs.clear();
        this.#scan = scan;
        this.#scanFiles = new Set(scanFiles);
    }

    /**
     * The handle for one built config program, or undefined when nothing is
     * kept for this scan. What was kept for another build of the program is
     * dropped at once: it no longer applies, and the check about to run would
     * otherwise hold both.
     */
    forProgram(key, program, request, configDiagnostics) {
        if (this.#scan === null) return undefined;
        const fingerprint = programFingerprint(
            program,
            request,
            configDiagnostics,
        );
        if (this.#programs.get(key)?.fingerprint !== fingerprint)
            this.#programs.delete(key);
        return new ProgramAhead(
            this.#programs,
            key,
            fingerprint,
            (relative) =>
                this.#scanFiles.has(relative) &&
                !request.requestedSet.has(relative),
        );
    }

    /** Drop what was kept for a program whose build or check failed. */
    forget(key) {
        this.#programs.delete(key);
    }
}

/** What one built program can take from, or keep for, a later request. */
class ProgramAhead {
    #programs;
    #key;
    #fingerprint;

    constructor(programs, key, fingerprint, later) {
        this.#programs = programs;
        this.#key = key;
        this.#fingerprint = fingerprint;
        /** Whether a later request of the scan names a file. */
        this.later = later;
    }

    /**
     * What was kept when it holds every one of `relatives`, or undefined:
     * one missing file means checking the program again, and that check
     * answers them all.
     */
    covering(relatives) {
        const kept = this.#programs.get(this.#key);
        if (kept === undefined) return undefined;
        return relatives.every((relative) => kept.files.has(relative))
            ? kept
            : undefined;
    }

    /**
     * Keep a check's results: each later file's contribution, without its
     * `reads`, with the names of the files its facts were resolved against
     * and the paths it probed, and the program's call argument pairs.
     */
    keep(files, callArguments) {
        this.#programs.set(this.#key, {
            fingerprint: this.#fingerprint,
            files,
            callArguments,
        });
    }
}

/**
 * What a program's check and facts depend on: its options and root files,
 * each file's name, bytes and module resolutions, and the parts of the
 * request a contribution is built from (which config owns which file, the
 * configs the request builds, what the bundler config could not read).
 */
function programFingerprint(program, request, configDiagnostics) {
    const hash = createHash("sha256");
    const add = (value) => hash.update(`${value}\0`);
    add(JSON.stringify(program.getCompilerOptions()));
    add(JSON.stringify(program.getRootFileNames()));
    add(request.owner ?? "");
    add(JSON.stringify([...request.owners]));
    add(JSON.stringify([...(request.programConfigs ?? [])]));
    add(JSON.stringify(configDiagnostics));
    for (const sourceFile of program.getSourceFiles()) {
        add(sourceFile.fileName);
        add(parsedContentHashes.get(sourceFile) ?? digest(sourceFile.text));
        add(sourceFile.redirectInfo?.redirectTarget.fileName ?? "");
        program.forEachResolvedModule((resolution, name, mode) => {
            const resolved = resolution.resolvedModule;
            add(
                `${name}\u0001${mode}\u0001${resolved?.resolvedFileName ?? ""}\u0001${resolved?.extension ?? ""}`,
            );
        }, sourceFile);
        program.forEachResolvedTypeReferenceDirective?.(
            (resolution, name, mode) =>
                add(
                    `${name}\u0001${mode}\u0001${resolution.resolvedTypeReferenceDirective?.resolvedFileName ?? ""}`,
                ),
            sourceFile,
        );
    }
    return hash.digest("hex");
}

function digest(text) {
    return createHash("sha256").update(text).digest("hex");
}
