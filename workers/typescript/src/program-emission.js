/**
 * Emitting the requested files a built program covers: from the program's
 * whole check, or from what an earlier request of the same scan kept of
 * that check (see checked-ahead.js).
 */

import { callArgumentPairs } from "./call-argument-sites.js";
import { declarationTracker } from "./declaration-tracker.js";
import { collectFile, OWNER_KEY_PREFIX } from "./file-facts.js";
import {
    anchoredAt,
    programDiagnostics,
    programWideCarrier,
} from "./program-diagnostics.js";
import { belowNodeModules, relativeInside } from "./project-paths.js";
import { parsedContentHashes } from "./source-caches.js";

/**
 * Emit the files of a built program the request names and no other program
 * answers, and return the program's call argument pairs.
 *
 * @param {object} program the built program
 * @param {object} request the request's state (see buildRequest)
 * @param {{fallback: boolean, configDiagnostics: object[], owners: Map<string, string>, skipped: (relative: string|null) => boolean, belongs: (relative: string) => boolean, onChecked: (relative: string|null) => void, ahead?: object}} how
 *   `ahead` is the program's handle from CheckedAhead, absent when nothing is kept
 * @returns {string[]}
 */
export function emitProgramFiles(program, request, how) {
    const { skipped, ahead } = how;
    const now = [];
    for (const sourceFile of program.getSourceFiles()) {
        const relative = relativeInside(request.root, sourceFile.fileName);
        if (!skipped(relative) && redirectReadsAgree(sourceFile))
            now.push(relative);
    }
    const kept = ahead?.covering(now);
    if (kept !== undefined) {
        // The check these files' facts came from ran in an earlier request;
        // the progress this one reports moves as if it ran again. Each kept
        // file is taken once: a request sent again finds it gone and checks.
        for (const sourceFile of program.getSourceFiles())
            how.onChecked(relativeInside(request.root, sourceFile.fileName));
        emitFiles(program, request, how, (sourceFile, relative) => {
            const entry = kept.files.get(relative);
            kept.files.delete(relative);
            return entry;
        });
        return kept.callArguments;
    }
    return emitChecked(program, request, how);
}

/**
 * Check the program whole and collect its requested files' facts, and with
 * them, in the same program order, those of the files a later request of the
 * scan names, which are kept rather than emitted.
 */
function emitChecked(program, request, how) {
    const { root, maxFileBytes, owner } = request;
    const { fallback, configDiagnostics, owners, belongs, ahead } = how;
    const tracker = declarationTracker(program.getTypeChecker());
    const { byFile: diagnosticsByFile, programLevel: compilerLevel } =
        programDiagnostics(
            program,
            root,
            maxFileBytes,
            fallback,
            fallback && request.fallbackOrphaned === true,
            request.programConfigs ?? new Set(),
            how.onChecked,
        );
    // A bundler config the program's options were read from counts as
    // its configuration: what could not be read of it applies to all.
    const programLevel = [...compilerLevel, ...configDiagnostics];

    // A diagnostic that names no file describes the whole program, so it
    // is reported once, on one fixed file of the program. The carrier is
    // chosen from the program itself, never from the request: a project is
    // sent in batches and an incremental scan sends only changed files, so
    // a carrier taken from each request repeats the diagnostic once per
    // batch and keeps every copy in the graph. Only a request that names
    // the carrier reports it.
    const carrier = programWideCarrier(program, root, owner, owners);
    const later = (relative) =>
        ahead !== undefined &&
        relative !== null &&
        !belowNodeModules(relative) &&
        !(owners.has(relative) && owners.get(relative) !== owner) &&
        ahead.later(relative);
    const keptFiles = new Map();
    const collect = (sourceFile, relative) => {
        const probes = [];
        tracker.files = new Set();
        const contribution = collectFile(
            request,
            program,
            sourceFile,
            { tracker, probes, belongs },
            {
                own: diagnosticsByFile.get(relative) ?? [],
                programWide:
                    relative === carrier
                        ? anchoredAt(programLevel, relative)
                        : [],
            },
        );
        return {
            contribution,
            declarationFiles: [...tracker.files].map((file) => file.fileName),
            probes,
        };
    };
    emitFiles(program, request, how, collect, (sourceFile, relative) => {
        if (later(relative) && redirectReadsAgree(sourceFile))
            keptFiles.set(relative, collect(sourceFile, relative));
    });
    const callArguments = callArgumentPairs(
        program,
        root,
        request.exclusions,
        belongs,
    );
    ahead?.keep(keptFiles, callArguments);
    return callArguments;
}

/**
 * Emit each requested file of the program, in program order, with the facts
 * `factsOf` gives it; `other` sees every file that is not emitted.
 */
function emitFiles(program, request, how, factsOf, other = () => {}) {
    const { root, emitted, emit } = request;
    for (const sourceFile of program.getSourceFiles()) {
        const relative = relativeInside(root, sourceFile.fileName);
        if (how.skipped(relative)) {
            other(sourceFile, relative);
            continue;
        }
        if (!redirectReadsAgree(sourceFile)) {
            emit(
                factFreeContribution(
                    relative,
                    "TS_REDIRECTED_SOURCE_UNVERIFIED",
                    "TypeScript resolved this file as a duplicate of another copy of the same package whose bytes differ, so its facts would describe the other copy.",
                ),
            );
            emitted.add(relative);
            continue;
        }
        const { contribution, declarationFiles, probes } = factsOf(
            sourceFile,
            relative,
        );
        // Every SourceFile the restricted host creates has an entry. One
        // without would reach the core with facts but no hash, which it
        // refuses as a contract violation instead of trusting the read.
        // A redirect is a view of its target; with the reads agreeing, its
        // own bytes are what the facts describe.
        const contentHash = parsedContentHashes.get(
            sourceFile.redirectInfo?.unredirected ?? sourceFile,
        );
        if (contentHash !== undefined) {
            contribution.content_hash = contentHash;
        }
        contribution.program = request.program;
        // A file no config lists is emitted by whichever program reaches
        // it first, so its facts follow other files' imports, which no
        // read of its own records; the core rebuilds it whenever a
        // program a config describes was rebuilt.
        if (!how.owners.has(relative)) contribution.listed = false;
        request.attribution.requested(
            program,
            sourceFile,
            relative,
            declarationFiles.map((fileName) => ({ fileName })),
            probes,
            request.program,
        );
        emit(contribution);
        emitted.add(relative);
    }
}

/**
 * Whether a redirect SourceFile's facts provably come from its own path's
 * bytes; any other file's always do.
 *
 * TypeScript loads one copy of a package name@version and makes every further
 * copy a redirect to it, so a duplicate path's facts are computed from the
 * first copy. That is only a fact about the duplicate when the host read both
 * and the two reads hashed the same. Attaching the target's hash instead would
 * fail verification on every scan of a project whose copies differ.
 */
function redirectReadsAgree(sourceFile) {
    const redirect = sourceFile.redirectInfo;
    if (redirect === undefined) return true;
    const own =
        redirect.unredirected === undefined
            ? undefined
            : parsedContentHashes.get(redirect.unredirected);
    const target = parsedContentHashes.get(redirect.redirectTarget);
    return own !== undefined && own === target;
}

/** A contribution with no facts, only a diagnostic saying why. */
export function factFreeContribution(relative, code, message) {
    return {
        owner_key: `${OWNER_KEY_PREFIX}${relative}`,
        nodes: [],
        edges: [],
        diagnostics: [
            {
                severity: "error",
                code,
                message,
                evidence: { path: relative, start_line: 1, end_line: 1 },
            },
        ],
    };
}
