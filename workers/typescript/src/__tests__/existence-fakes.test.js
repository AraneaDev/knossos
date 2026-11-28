import { describe, expect, it } from "vitest";

import { assertionAt, scan } from "./support/test-case-facts.mjs";

// GS-15 (3): a value the test made as a stand-in that the worker names no
// double for, a module-mocked import or an object literal of `vi.fn()`s, is
// a `fake` operand, so the core can tell an existence check on it.

const MAILER = [
    "export function sendEmail(to: string): boolean { return to !== ''; }",
    "export function sendSms(to: string): boolean { return to !== ''; }",
    "export const RETRIES = 3;",
    "",
].join("\n");

const REPO = [
    "export interface Repo { find(id: number): number; }",
    "export function lookup(repo: Repo): number { return repo.find(1); }",
    "",
].join("\n");

function operandAt(source, line, extra = {}) {
    const { nodes } = scan({
        "src/mailer.ts": MAILER,
        "src/repo.ts": REPO,
        ...extra,
        "tests/it.test.ts": source.join("\n"),
    });
    return assertionAt(nodes, "tests/it.test.ts", line).operands[0];
}

describe("a module-mocked import", () => {
    it("is a fake when the factory makes it a vi.fn()", () => {
        const source = [
            "import { expect, it, vi } from 'vitest';",
            "import { sendEmail, sendSms as sms } from '../src/mailer';",
            "vi.mock('../src/mailer', () => ({",
            "  sendEmail: vi.fn(),",
            "  sendSms: vi.fn().mockReturnValue(true),",
            "}));",
            "it('exists', () => {",
            "  expect(sendEmail).toBeDefined();",
            "  expect(sms).toBeTruthy();",
            "});",
            "",
        ];

        expect(operandAt(source, 8)).toEqual({
            source: "unknown",
            text: "sendEmail",
            fake: true,
        });
        expect(operandAt(source, 9)).toMatchObject({ fake: true });
    });

    it("is no fake where the factory does not make it a double", () => {
        const source = (factory, specifier = "'../src/mailer'") => [
            "import { expect, it, vi } from 'vitest';",
            "import { sendEmail, RETRIES } from '../src/mailer';",
            `vi.mock(${specifier}${factory});`,
            "it('exists', () => {",
            "  expect(sendEmail).toBeDefined();",
            "  expect(RETRIES).toBeDefined();",
            "});",
            "",
        ];
        const fake = (lines, line = 5) => operandAt(lines, line).fake;

        // A key the factory sets to a value of its own, or leaves out.
        expect(
            fake(source(", () => ({ sendEmail: (to: string) => true })")),
        ).toBeUndefined();
        expect(fake(source(", () => ({ sendSms: vi.fn() })"))).toBeUndefined();
        expect(
            fake(source(", () => ({ sendEmail: vi.fn(), RETRIES: 3 })"), 6),
        ).toBeUndefined();
        // An automock keeps a constant as it is, and a mock of another module replaces nothing imported here.
        expect(fake(source(""))).toBeUndefined();
        expect(
            fake(source(", () => ({ sendEmail: vi.fn() })", "'../src/repo'")),
        ).toBeUndefined();
    });

    it("is no fake when the mock is not hoisted", () => {
        expect(
            operandAt(
                [
                    "import { expect, it, jest } from '@jest/globals';",
                    "import { sendEmail } from '../src/mailer';",
                    "it('exists', () => {",
                    "  jest.doMock('../src/mailer', () => ({ sendEmail: jest.fn() }));",
                    "  expect(sendEmail).toBeDefined();",
                    "});",
                    "",
                ],
                5,
            ).fake,
        ).toBeUndefined();
    });
});

describe("an object-literal fake", () => {
    it("is a fake when every property is a vi.fn() chain", () => {
        const operand = operandAt(
            [
                "import { expect, it, vi } from 'vitest';",
                "import { Repo } from '../src/repo';",
                "it('exists', () => {",
                "  const fake = { find: vi.fn().mockReturnValue(1) } as unknown as Repo;",
                "  expect(fake).not.toBeNull();",
                "});",
                "",
            ],
            5,
        );

        expect(operand).toEqual({
            source: "unknown",
            text: "fake",
            fake: true,
        });
    });

    it("is no fake with a real value, a spread or a reassignable binding", () => {
        const at = (declaration) =>
            operandAt(
                [
                    "import { expect, it, vi } from 'vitest';",
                    "import { Repo } from '../src/repo';",
                    "it('exists', () => {",
                    `  ${declaration}`,
                    "  expect(fake).toBeDefined();",
                    "});",
                    "",
                ],
                5,
            ).fake;

        expect(
            at("const fake = { find: vi.fn().mockReturnValue(1), id: 1 };"),
        ).toBeUndefined();
        expect(at("const fake = { ...{ find: vi.fn() } };")).toBeUndefined();
        expect(at("const fake = {};")).toBeUndefined();
        expect(
            at("let fake = { find: vi.fn().mockReturnValue(1) };"),
        ).toBeUndefined();
        expect(at("const fake = new Map();")).toBeUndefined();
    });
});
