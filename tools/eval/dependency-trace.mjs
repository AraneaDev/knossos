// The caller supplies the snapshot-checking request wrapper from bound.mjs.
// Never resolve a second hop by display name.
const identified = (n) =>
    typeof n?.id === "string" &&
    n.id.trim() &&
    typeof n.canonical_name === "string" &&
    n.canonical_name.trim();
export async function traceCallers(
    root,
    { prior = 0, leftOut, rootId, callerFile },
    request,
) {
    const reasons = new Set(),
        usages = [],
        pending = new Map(),
        leads = [],
        candidates = new Map();
    if (leftOut !== 0)
        reasons.add(leftOut > 0 ? "omitted_files" : "unknown_scan_coverage");
    let count = prior;
    let choices;
    async function expand(symbol, hop, expected, inherited = false) {
        if (count >= 12) {
            reasons.add("request_limit");
            return;
        }
        count++;
        const r = await request("list_usages", {
            symbol,
            edge_kinds: ["calls"],
            response_profile: "full",
            limit: 100,
        });
        const { target, usages: rows, bounds } = r.data;
        if (r.answer.state !== "complete") {
            for (const reason of r.answer.reasons?.length
                ? r.answer.reasons
                : ["incomplete"])
                reasons.add(reason);
        }
        if (r.data.ambiguous || !identified(target) || !Array.isArray(rows)) {
            if (
                hop === 1 &&
                r.data.ambiguous &&
                Array.isArray(r.data.candidates)
            ) {
                choices = r.data.candidates
                    .filter(identified)
                    .slice(0, 8)
                    .map((x) => x.canonical_name);
            }
            if (r.answer.state === "complete") reasons.add("unresolved");
            return;
        }
        if (
            expected &&
            (target.id !== expected.id ||
                (expected.canonical_name &&
                    target.canonical_name !== expected.canonical_name))
        )
            throw Error("Caller identity mismatch");
        if (
            r.truncated ||
            r.presentation?.usages?.more ||
            bounds?.total_matched > rows.length
        )
            reasons.add("truncated");
        for (const row of rows) {
            if (callerFile && row.path && row.path !== callerFile) continue;
            if (usages.length >= 100) {
                reasons.add("site_limit");
                break;
            }
            const uncertain = inherited || row.confidence === "probable";
            if (uncertain) reasons.add("uncertain_dispatch");
            const caller = row.source;
            if (
                row.kind !== "calls" ||
                row.via_supertype ||
                !["certain", "probable"].includes(row.confidence)
            ) {
                reasons.add("uncertain_dispatch");
                continue;
            }
            if (
                !identified(caller) ||
                !row.path ||
                !Number.isSafeInteger(row.start_line) ||
                row.start_line < 1
            ) {
                reasons.add("unlocated_caller");
                continue;
            }
            if (uncertain && leads.length >= 100) {
                reasons.add("site_limit");
                continue;
            }
            (uncertain ? leads : usages).push({
                ...(uncertain ? { path_confidence: "probable" } : {}),
                hop,
                caller: caller.canonical_name,
                callee: target.canonical_name,
                path: row.path,
                line: row.start_line,
            });
            if (hop === 1 && caller.id !== target.id) {
                if (!["function", "method"].includes(caller.kind))
                    reasons.add("unsupported_caller");
                else (uncertain ? candidates : pending).set(caller.id, caller);
            }
        }
        return target;
    }
    const resolved = await expand(root, 1, rootId ? { id: rootId } : null);
    for (const caller of pending.values()) {
        if (usages.length >= 100) {
            reasons.add("site_limit");
            break;
        }
        await expand(caller.id, 2, caller);
    }
    for (const caller of candidates.values()) {
        if (pending.has(caller.id)) continue;
        if (usages.length + leads.length >= 100) {
            reasons.add("site_limit");
            break;
        }
        await expand(caller.id, 2, caller, true);
    }
    if (usages.length + leads.length > 100) {
        reasons.add("site_limit");
        leads.length = 100 - usages.length;
    }
    return {
        ...(callerFile && { caller_file: callerFile }),
        ...(choices?.length && { choices }),
        ...(leads.length
            ? {
                  leads,
                  warning: "Verify every hop in leads against source.",
              }
            : {}),
        state: !resolved
            ? "inconclusive"
            : reasons.size
              ? "partial"
              : "complete",
        reasons: [...reasons],
        scope: "Indexed static calls only",
        usages,
    };
}
