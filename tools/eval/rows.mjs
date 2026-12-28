/**
 * Read a compact answer's rows in full. `data.row_defaults` states the ordinary
 * value of a field once, keyed by list when the tool has more than one, and a
 * row leaves out what matches it, as well as an `end_line` equal to its start.
 */
export function wholeRows(data) {
    const stated = data?.row_defaults;
    if (!stated) return data;
    const keyed = Object.values(stated).every(
        (value) => value !== null && typeof value === "object",
    );
    const lists = ["usages", "dependants", "test_files"];
    const perList = keyed
        ? stated
        : Object.fromEntries(
              lists
                  .filter((k) => Array.isArray(data[k]))
                  .map((k) => [k, stated]),
          );
    const whole = globalThis.structuredClone(data);
    for (const [path, defaults] of Object.entries(perList)) {
        const keys = path.split(".");
        const last = keys.pop();
        const parent = keys.reduce((at, key) => at?.[key], whole);
        if (!Array.isArray(parent?.[last])) continue;
        parent[last] = parent[last].map((row) => ({
            ...defaults,
            ...(row.start_line ? { end_line: row.start_line } : {}),
            ...row,
        }));
    }
    return whole;
}
