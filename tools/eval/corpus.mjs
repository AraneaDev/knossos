/** Public corpus helpers and command-line replay entry point. */
export * from "./corpus-data.mjs";

if (import.meta.main) {
    void import("./corpus-replay.mjs").then(({ main }) => main());
}
