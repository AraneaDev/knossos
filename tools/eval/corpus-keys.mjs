/** Private, source-reviewed answer keys. No analyzer output is consulted here. */
const label = (value) =>
    typeof value === "string" && value.trim() === value && value.length > 0;
const record = (value) =>
    value !== null && typeof value === "object" && !Array.isArray(value);
const relative = (file) =>
    label(file) &&
    !file.includes("\0") &&
    !file.includes("\\") &&
    !/^[a-z]:/i.test(file) &&
    file.split("/").every((part) => !["", ".", "..", ".git"].includes(part));
const lineNumber = (line) => Number.isSafeInteger(line) && line > 0;

/** Validate scope and facts while retaining repeated occurrences at one site. */
function checkFacts(item) {
    for (const field of ["expected", "excluded", "limitations"]) {
        if (!Array.isArray(item[field]) || !item[field].every(label))
            throw Error("invalid " + field);
    }
    const excluded = new Set(item.excluded);
    if (item.expected.some((fact) => excluded.has(fact)))
        throw Error("contradictory facts");
    if (
        typeof item.exhaustive !== "boolean" ||
        typeof item.unknown !== "boolean" ||
        (item.unknown && (item.exhaustive || !item.limitations.length)) ||
        (!item.unknown && !item.exhaustive && !item.expected.length)
    )
        throw Error("inconsistent unknown or exhaustive answer");
}

/** Bind each query to a source location or an explicit set of paths. */
function checkQuery({ query }) {
    if (!record(query?.args)) throw Error("invalid query");
    const { tool, args, resolve } = query;
    if (tool === "list_usages" || tool === "impact_analysis") {
        if (
            !label(resolve?.name) ||
            !relative(resolve.path) ||
            !lineNumber(resolve.line)
        )
            throw Error("invalid symbol location");
        return { path: resolve.path, line: resolve.line };
    }
    if (resolve !== undefined) throw Error("unexpected symbol location");
    if (
        tool === "test_impact" &&
        Array.isArray(args.files) &&
        args.files.length &&
        args.files.every(relative)
    )
        return;
    if (tool === "file_history" && relative(args.path)) return;
    throw Error("invalid query tool or paths");
}

/** Look up literal paths in Git. Neither links nor filters can redirect source reads. */
function evidenceReader(target, localGit) {
    const git = (...args) => localGit(target.path, ...args);
    let history;
    const entries = new Map();
    const lines = new Map();
    return async (entry) => {
        if (!relative(entry?.path)) throw Error("invalid evidence path");
        const { path, line, absent, commit } = entry;
        if (commit !== undefined) {
            history ??= new Set(
                (
                    await git(
                        "rev-list",
                        "--max-count=" + target.historyDepth,
                        target.commit,
                    )
                )
                    .trim()
                    .split("\n"),
            );
            if (!history.has(commit)) throw Error("outside pinned history");
        }
        const pin = commit ?? target.commit;
        const key = pin + ":" + path;
        if (!entries.has(key))
            entries.set(
                key,
                await git(
                    "--literal-pathspecs",
                    "ls-tree",
                    "-z",
                    pin,
                    "--",
                    path,
                ),
            );
        const found = entries.get(key);
        if (absent !== undefined) {
            if (absent !== true || line !== undefined || found)
                throw Error("invalid absence evidence");
            return;
        }
        const oid = /^100(?:644|755) blob ([a-f0-9]{40})\t/.exec(found)?.[1];
        if (!oid) throw Error("missing evidence file");
        if (commit !== undefined && line === undefined) return;
        if (!lines.has(oid)) {
            const text = await git("cat-file", "blob", oid);
            lines.set(
                oid,
                text ? text.replace(/\n$/, "").split("\n").length : 0,
            );
        }
        if (!lineNumber(line) || line > lines.get(oid))
            throw Error("invalid evidence line");
    };
}

/** Validate all private cases against the exact targets and their local history. */
export async function validateKeys(data, targets, localGit) {
    if (!Array.isArray(data?.cases) || !data.cases.length)
        throw Error("expected nonempty answer cases");
    const seen = new Set();
    const readers = new Map();
    for (const item of data.cases) {
        if (!label(item?.id) || !/^[a-z0-9-]+$/.test(item.id))
            throw Error("invalid case id");
        if (seen.has(item.id)) throw Error("duplicate case " + item.id);
        seen.add(item.id);
        try {
            const target = targets.find((t) => t.id === item.target);
            if (!target || target.commit !== item.commit)
                throw Error("invalid target pin");
            checkFacts(item);
            const location = checkQuery(item);
            if (!Array.isArray(item.evidence) || !item.evidence.length)
                throw Error("missing evidence");
            if (!readers.has(target))
                readers.set(target, evidenceReader(target, localGit));
            const verify = readers.get(target);
            if (location) await verify(location);
            for (const entry of item.evidence) await verify(entry);
        } catch (error) {
            throw Error("case " + item.id + ": " + error.message, {
                cause: error,
            });
        }
    }
}
