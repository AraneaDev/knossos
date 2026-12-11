import { describe, expect, it } from "vitest";

import { scan, testAt } from "./support/test-case-facts.mjs";

// A call into production that no import names: a function a setup hook took
// from `await import()` into a variable typed by the module, and what that
// function hands back. A test that calls it before asserting on a double is
// an interaction test, so its production calls must not read as none.

describe("a production call no import names", () => {
    it("counts a function setup took from a dynamic import, and what it hands back", () => {
        const { nodes } = scan({
            "src/reporter.ts": [
                "export function useReporter(): { report: (m: string) => void } {",
                "  return { report: (m: string) => { void m; } };",
                "}",
                "",
            ].join("\n"),
            "tests/reporter.test.ts": [
                "import { beforeEach, expect, it, vi } from 'vitest';",
                "type Mod = typeof import('../src/reporter');",
                "let useReporter: Mod['useReporter'];",
                "const post = vi.fn();",
                "beforeEach(async () => {",
                "  useReporter = (await import('../src/reporter')).useReporter;",
                "});",
                "it('reports', () => {",
                "  const { report } = useReporter();",
                "  report('boom');",
                "  expect(post).not.toHaveBeenCalled();",
                "});",
                "",
            ].join("\n"),
        });

        expect(
            testAt(nodes, "tests/reporter.test.ts", 8).attributes,
        ).toMatchObject({
            production_calls: 2,
            subjects: ["src/reporter.ts"],
        });
    });
});
