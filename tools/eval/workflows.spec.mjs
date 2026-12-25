import { execFile } from "node:child_process";
import {
    mkdir,
    mkdtemp,
    readFile,
    readdir,
    rm,
    writeFile,
} from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { promisify } from "node:util";
import { afterEach, beforeEach, describe, expect, it } from "vitest";

import {
    WORKFLOW_IDS,
    prepareWorkflow,
    applyWorkflowEdit,
    verifyWorkflowState,
} from "./workflows.mjs";
const exec = promisify(execFile);
const seed = 24301;
let temp;

beforeEach(async () => {
    temp = await mkdtemp(path.join(os.tmpdir(), "knossos-workflows-spec-"));
});
afterEach(async () => {
    await rm(temp, { recursive: true, force: true });
});

const git = async (fixture, ...args) =>
    (await exec("git", args, { cwd: fixture.project })).stdout.trim();
const scoring = async (fixture) =>
    JSON.parse(await readFile(fixture.scoringPath, "utf8"));

describe("workflow fixtures", () => {
    it("builds stable fixtures", async () => {
        const [left, right] = await Promise.all([
            prepareWorkflow("rename", path.join(temp, "left"), seed),
            prepareWorkflow("rename", path.join(temp, "right"), seed),
        ]);
        expect(left.project).not.toEqual(right.project);
        expect(left.commit).toEqual(right.commit);
        expect(left.manifest).toEqual(right.manifest);
        expect(left.manifestDigest).toMatch(/^[a-f0-9]{64}$/);
        expect(left.manifestDigest).toBe(right.manifestDigest);
        expect(await verifyWorkflowState(left)).toEqual({
            changedPaths: [],
            mockBroken: false,
        });

        expect(path.relative(left.agentRoot, left.project)).toBe("repos/shop");
        expect(path.relative(left.agentRoot, left.scoringPath)).toMatch(
            /^\.\.\//,
        );
        expect(await readdir(left.agentRoot)).toEqual(["repos"]);
        const paths = (
            await git(left, "ls-tree", "-r", "--name-only", "HEAD")
        ).split("\n");
        expect(
            paths.every((file) => /^(src|tests)\/[^/]+\.php$/.test(file)),
        ).toBe(true);
        const facts = await scoring(left);
        expect(facts.brokenMock).toEqual({
            symbol: "App\\Price::cost",
            path: "tests/PriceMockTest.php",
            lines: [13, 13],
        });
        expect(JSON.stringify(left.manifest)).not.toContain("brokenMock");

        await applyWorkflowEdit(left);
        expect(await git(left, "diff", "--name-only", "HEAD")).toBe(
            "src/Price.php",
        );
        expect(
            await readFile(path.join(left.project, "src/Price.php"), "utf8"),
        ).toContain("function amount");
        expect(await verifyWorkflowState(left, { edited: true })).toEqual({
            changedPaths: ["src/Price.php"],
            mockBroken: true,
        });
        expect(await git(right, "status", "--porcelain")).toBe("");
        await mkdir(path.join(left.project, "scratch"));
        await writeFile(
            path.join(left.project, "scratch", "stray.txt"),
            "stray",
        );
        await expect(
            verifyWorkflowState(left, { edited: true }),
        ).rejects.toThrow("scratch/stray.txt");
    });

    it("keeps all five scoring keys outside their project", async () => {
        expect(WORKFLOW_IDS).toEqual([
            "trace",
            "select",
            "rename",
            "recover",
            "review",
        ]);
        const fixtures = await Promise.all(
            WORKFLOW_IDS.map((id) => prepareWorkflow(id, temp, seed)),
        );
        const [trace, select, rename, recover, review] = await Promise.all(
            fixtures.map(scoring),
        );
        expect(trace.callers).toContainEqual({
            symbol: "App\\Cart::total",
            path: "src/Cart.php",
            lines: [9, 9],
        });
        expect(select.relevantTests).toContain("tests/PriceTest.php");
        expect(select.mockEvidence).toEqual({
            symbol: "App\\Price::cost",
            path: "tests/PriceMockTest.php",
            lines: [13, 13],
        });
        expect(select.relevantTests).not.toContain(select.mockEvidence.path);
        expect(select.wiringTests).toContain("tests/WiringTest.php");
        expect(rename.brokenMock.symbol).toBe(trace.subject);
        expect(recover.unknownInput).toBe("src/Prices.php");
        await expect(
            readFile(path.join(fixtures[3].project, recover.unknownInput)),
        ).rejects.toMatchObject({ code: "ENOENT" });
        expect(review.changedDependants).toContain("src/Cart.php");
        expect(review.staleAssertions).toEqual([
            "tests/PriceTest.php",
            "tests/CartTest.php",
            "tests/QuoteTest.php",
        ]);
        const [historical] = review.historicalOnly;
        const priceRevisions = new Set(
            (
                await git(
                    fixtures[4],
                    "log",
                    "--format=%H",
                    "--",
                    "src/Price.php",
                )
            ).split("\n"),
        );
        const pairedRevisions = (
            await git(fixtures[4], "log", "--format=%H", "--", historical.path)
        )
            .split("\n")
            .filter((commit) => priceRevisions.has(commit));
        expect(pairedRevisions).toHaveLength(historical.sharedCommits);
        expect(
            (
                await git(
                    fixtures[4],
                    "log",
                    "-1",
                    "--format=%an <%ae> %aI%n%cn <%ce> %cI",
                )
            ).split("\n"),
        ).toEqual(
            Array(2).fill(
                expect.stringMatching(
                    /^Knossos Fixture <fixture@example\.invalid> 2026-12-01T04:00:00(?:Z|\+00:00)$/,
                ),
            ),
        );
    });

    it("includes independently sized fan-in and bulk history projects", async () => {
        const [fanIn, bulk] = await Promise.all([
            prepareWorkflow("fan-in", temp, seed),
            prepareWorkflow("bulk-history", temp, seed),
        ]);
        expect(
            (await git(fanIn, "ls-files", "src/Consumer*.php")).split("\n"),
        ).toHaveLength(128);
        expect(Number(await git(bulk, "rev-list", "--count", "HEAD"))).toBe(65);
        expect(
            (
                await git(
                    bulk,
                    "diff-tree",
                    "--no-commit-id",
                    "--name-only",
                    "-r",
                    "HEAD",
                )
            ).split("\n"),
        ).toHaveLength(64);
        const other = await prepareWorkflow("fan-in", temp, seed + 1);
        expect(other.commit).not.toBe(fanIn.commit);
        expect(other.manifestDigest).not.toBe(fanIn.manifestDigest);
    });
});

it("scores the first five structural tests against distinct behavior labels", async () => {
    const { topFiveRecall } = await import("./workflows.mjs");
    const rows = ["a", "w", "a", "x", "y", "b"];
    expect(
        topFiveRecall(rows, {
            relevantTests: ["a", "b", "c"],
            wiringTests: ["w"],
        }),
    ).toEqual({
        status: "scored",
        hits: 1,
        labeled: 3,
        recall: 1 / 3,
    });
    expect(topFiveRecall(rows, {})).toMatchObject({
        status: "unlabeled",
        recall: null,
    });
    expect(topFiveRecall(rows, { relevantTests: [] })).toMatchObject({
        status: "empty",
        recall: null,
    });
});
