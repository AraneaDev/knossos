import { wholeRows } from "./rows.mjs";

// Evaluation only. Keep the public MCP contract unchanged.
import { Buffer } from "node:buffer";
const size = (x) => Buffer.byteLength(JSON.stringify(x));
export function compact(name, r) {
    if (
        r.schema_version !== 2 ||
        r.error ||
        r.freshness?.state !== "fresh" ||
        !r.answer ||
        !r.presentation ||
        Object.entries(r.presentation).some(
            ([section, p]) =>
                p.more &&
                !(
                    name === "test_impact" &&
                    ["evidence", "test_declarations"].includes(section)
                ),
        )
    )
        return r;
    const d = wholeRows(r.data);
    if (!d) return r;
    let data;
    switch (name) {
        case "list_usages":
            if (!Array.isArray(d.usages)) return r;
            data = {
                target: d.target,
                usages: d.usages.map(
                    ({
                        path,
                        start_line,
                        end_line,
                        source,
                        kind,
                        confidence,
                        test,
                    }) => ({
                        path,
                        start_line,
                        end_line,
                        source,
                        kind,
                        confidence,
                        test,
                    }),
                ),
            };
            break;
        case "verify_test_doubles":
            if (!Array.isArray(d.doubles)) return r;
            data = { symbol: d.symbol, doubles: d.doubles, summary: d.summary };
            break;
        case "test_impact": {
            if (
                !d.bounds ||
                ![
                    d.changed_files,
                    d.unresolved_files,
                    d.test_files,
                    d.test_files_via_wiring,
                ].every(Array.isArray)
            )
                return r;
            const sites = (rows) =>
                rows.map(
                    ({ path, reason_code, distance, path_confidence }) => ({
                        path,
                        reason_code,
                        distance,
                        path_confidence,
                    }),
                );
            data = {
                changed_files: d.changed_files,
                unresolved_files: d.unresolved_files,
                test_files: sites(d.test_files),
                test_files_via_wiring: sites(d.test_files_via_wiring),
                bounds: { max_depth: d.bounds.max_depth },
            };
            break;
        }
        default:
            return r;
    }
    const result = {
        project_id: r.project_id,
        snapshot_id: r.snapshot_id,
        answer: r.answer,
        freshness: { state: r.freshness.state },
        warnings: r.warnings,
        actions: r.actions,
        data,
    };
    // Keep the first auxiliary pages with their exact counts and next actions.
    // A missing primary row must never masquerade as an empty result.
    if (Object.values(r.presentation).some((p) => p.more)) {
        result.presentation = r.presentation;
        result.evidence = r.evidence;
        data.test_declarations = d.test_declarations;
    }
    if (r.answer.state !== "complete")
        Object.assign(result, {
            summary: r.summary,
            presentation: r.presentation,
        });
    return size(result) < size(r) ? result : r;
}
