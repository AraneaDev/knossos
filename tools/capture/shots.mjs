/**
 * Dev-only. The captures as data: one entry a shot, each a terminal size, a
 * theme and the steps shoot.mjs plays in an isolated Claude Code session.
 * `kind: "terminal"` plays them in the terminal pane (`knossos` with no
 * command) instead, where a key goes straight to the pane: `send`, not
 * `press`. `kind: "browser"` has no steps: page.mjs opens `knossos web` at
 * `size` ([width, height] in CSS pixels) in `theme`, and keeps the page as
 * `still` once `match` is on it.
 *
 * Steps:
 * - `type`: text typed into whatever has the keyboard (`delayMs` between keys,
 *   or between words with `words`).
 * - `send`: tmux key names, sent as they are.
 * - `submit`: runs its `steps` (typing into the prompt), then sends Enter only
 *   once the prompt line reads exactly `expect` and nothing matches `absent`;
 *   otherwise the prompt is cleared (ctrl+u) and typed again, twice at most,
 *   and the step fails without Enter.
 * - `press`: a key for the pane; the pane is given the keyboard first if it lost it.
 * - `focus`: gives the pane the keyboard (ctrl+x tab) unless it has it; with
 *   `field`, its open field; with `prompt`, hands it back to the prompt (Escape).
 * - `widen`: widens the pane (ctrl+x left) until it is `columns` wide.
 * - `resize`: resizes the terminal to `size` ([columns, rows]); the stills
 *   after it are taken at that size.
 * - `wait`: a visible beat: until `match` (a regex source, multiline) is on
 *   screen, or gone with `absent`, then a moment to read it. `fixture` names
 *   the FIXTURE entry the match depends on, for the error on a timeout.
 * - `hold`: keeps the screen as it is for `ms` (in a GIF, copies of the last frame).
 * - `edit`: writes `text` into a file of the worktree, above the first line
 *   holding `before`, as an edit would.
 * - `roll`: starts the GIF here, once the screen has stopped drawing.
 * - `cut`: ends the GIF's recording; the steps after it only take stills.
 * - `still`: once nothing on screen moves, keeps the screen as `name`.png.
 *
 * `type`, `send` and `press` take `until`, a regex that must be on screen
 * before the next step (within 20 s, or `untilMs`): a quick sync, not a beat the viewer sees. A `press`
 * whose `until` does not come is sent again.
 *
 * Tab digits and keys come from hooks/lib/chrome.ts (TABS, footerRows) and
 * the bindings Claude Code gives a plugin pane (ctrl+x tab, ctrl+x left).
 */

/**
 * What the shots expect of this project's graph and source. Each comes from
 * somewhere a refactor can move it; change it here, once, when it does.
 */
export const FIXTURE = {
    // The Hubs tab's first row, sorted by in-degree: marked as the tab opens.
    firstHub: "ArchitectureQueryService",
    // A top hub: the class in src/Result/ResultEnvelope.php, at this place on the Hubs
    // tab (so one `j` fewer marks it). Its blast radius has three rings.
    hub: "ResultEnvelope",
    hubRank: 7,
    // Letters of the hub's name the finder is given; ResultEnvelope must be the first match.
    hubLetters: "ResultEnv",
    // A command that reaches the hub in a few hops: ServeCommand::run in src/Cli/Command/ServeCommand.php.
    routeFrom: "ServeCommand::run",
    // The boundary pair the Boundaries tab marks first: the tests boundary of knossos.json and the
    // namespace boundary it depends on most.
    boundaryPair: "tests → Query",
    // A member of the largest cycle, drawn once the cycles have loaded: the Rust worker's, within one type.
    cycleDrawn: "Calls::picked_element",
    // The Issues tab's Over budget rule: max_php_function_lines in maintainability-budgets.json.
    overBudget: "functions over 127 lines",
    // The small file the hero's turn edits, and the line the edit goes above.
    edited: "hooks/lib/paths.ts",
    editAnchor: "function normalise",
};

/** A FIXTURE value inside a regex, matched as written. */
const lit = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");

/**
 * What no capture may show: the token count Claude Code's spinner gives
 * mid-turn (`↓ 82 tokens`, `↑ 1,204 tokens`, `1.2k tokens`). A GIF frame
 * that shows it is left out; a still that shows it fails. A plain count
 * such as the pane's own "12 tokens" is not the spinner's and stays.
 */
export const NEVER_SHOWN = String.raw`(?:[↓↑]\s*\d[\d,]*(?:\.\d+)?k?|\b\d+(?:\.\d+)?k) tokens\b`;

/** The GIF's frame interval: 8 frames a second. */
export const FRAME_MS = 125;
/** How long a `wait` lets the screen stand once its text is there. */
export const WAIT_MS = 1000;
/** What a `wait` costs in the GIF, on average: the time-lapsed wait itself plus WAIT_MS. */
export const WAIT_BUDGET_MS = 1500;
/** The longest the hero may play. */
export const HERO_MAX_MS = 30000;

/**
 * The terminal sizes. Claude Code grows a pane to 45% of the terminal at most,
 * so each is just wide enough for its pane width below.
 */
const SIZES = {
    hero: [214, 48],
    doc: [214, 48],
    wide: [312, 56],
    // The terminal pane takes the whole terminal: past 130 columns the marked row's detail sits beside the list.
    terminal: [160, 48],
};
/** How wide the pane is drawn at each size: past 130 columns it puts the marked row's detail beside a tab. */
const PANE = { 214: 96, 312: 140 };

export const STEP_KINDS = [
    "type",
    "send",
    "submit",
    "press",
    "focus",
    "widen",
    "resize",
    "wait",
    "hold",
    "edit",
    "roll",
    "cut",
    "still",
];

const wait = (step, match, more = {}) => ({ do: "wait", step, match, ...more });
const press = (key, until) => ({
    do: "press",
    key,
    ...(until ? { until } : {}),
});
const hold = (ms) => ({ do: "hold", ms });
const still = (name) => ({ do: "still", name });

/** Claude Code is up: its prompt, not a dialog's numbered choice. */
const ready = [wait("prompt", String.raw`^❯(?! *\d\.)`, { timeoutMs: 90000 })];

/**
 * A row of the slash command list: the command, two spaces or more, its
 * description. The selected row starts with `❯`; the prompt's own `❯ /knossos`
 * has no description after it, and spaces only, never a line break, part the
 * two. A description opens with a word or a parenthesis, never with the pane's
 * border, which follows a `❯ /knossos` left in the transcript.
 */
export const COMMAND_LIST = String.raw`^ *(?:❯ *)?/knossos(:graph)? {2,}[\w(]`;

/** The command list's row for `/knossos` itself, selected or not. */
export const COMMAND_LISTED = String.raw`^ *(?:❯ *)?/knossos +Toggle`;

/**
 * `/knossos`, then a space once the command is listed: the space closes the
 * list, since Enter on the list runs the highlighted knossos:graph skill
 * instead, which starts a model turn. Enter goes only once the prompt reads
 * `/knossos ` and the list is gone.
 */
export const knossosCommand = {
    do: "submit",
    expect: "/knossos ",
    absent: COMMAND_LIST,
    steps: [
        {
            do: "type",
            text: "/knossos",
            until: COMMAND_LISTED,
        },
        { do: "type", text: " " },
    ],
};

/** Opens the pane, gives it the keyboard and widens it to `columns`, so the tabs are named. */
const openPane = (columns, beat = true) => [
    // The first dashboard read can take a while on a busy machine: in a GIF a wait, so its seconds play as a time-lapse.
    ...(beat
        ? [knossosCommand, wait("pane open", "Overview", { timeoutMs: 60000 })]
        : [{ ...knossosCommand, until: "Overview", untilMs: 60000 }]),
    { do: "focus" },
    { do: "widen", columns },
    beat
        ? wait("pane widened", String.raw`Overview\s+Hubs\s+Boundaries`)
        : { do: "focus", until: String.raw`Overview\s+Hubs\s+Boundaries` },
];

/** A row the marker stands on, by its name: a one-glyph mark before the name (a kind letter, a change's `~`) is optional. A panel's edge is the marker's glyph too: before `◇` it heads a detail, and is no marker. */
export const marked = (name) => String.raw`▎ *(?:[^\s◇] +)?${lit(name)}\s`;

/**
 * The Hubs list with the marker on its row `index` (the first is 0), counted
 * down from the table's header: a `j` that was lost, or not yet drawn, is
 * pressed again rather than leaving the marker short of the hub. The marker
 * stands before a row's boundary (`■`); the edge of a detail beside the list
 * has the same glyph, after it.
 */
export const markedRow = (index) =>
    String.raw`NAME +BOUNDARY +IN +OUT +CROSS[^\n]*\n(?:[^▎■\n]*■[^\n]*\n){${index}}[^▎■\n]*▎[^■\n]*■`;

/** The finder's field: `f` opens it with the keys in it, checked before typing, so a word can never reach the prompt. */
const find = (text, fixture, delayMs = 0) => [
    press("f", String.raw`⌕ FIND`),
    { do: "focus", field: true },
    { do: "type", text, delayMs },
    wait(`found ${text}`, marked(FIXTURE[fixture]), { fixture }),
];

/**
 * The blast radius card once its rings have loaded: its title then counts the
 * dependents. While they load the title reads `reading…` before the count, or
 * has none, and the page is shorter than it will be.
 */
export const RINGS_LOADED = String.raw`BLAST RADIUS +[\d,]+\+? dependents`;

/** A file's detail with what depends on it, the last of it to load above the diff. */
export const FILE_LOADED = String.raw`DEPENDENCIES +used by`;

/**
 * Finds the hub and opens its detail, until its rings have loaded: `End`
 * scrolls to the bottom of the page as it is when pressed, and the rings
 * that load after it make the page taller under a view that stays put.
 */
const openHub = (delayMs = 0) => [
    ...find(FIXTURE.hubLetters, "hub", delayMs),
    { do: "send", keys: ["Enter"], until: RINGS_LOADED, untilMs: 60000 },
];

/** A still of one view: open the pane, do `steps`, keep the screen as `name`. */
const pane = (
    name,
    steps,
    { theme = "dark", size = SIZES.doc, base = false } = {},
) => ({
    size,
    theme,
    ...(base ? { base } : {}),
    steps: [...ready, ...openPane(PANE[size[0]], false), ...steps, still(name)],
});

/** The Changes heading's count of the session's own scans, one or more. */
export const THIS_SESSION = String.raw`scans\b.*\b[1-9]\d* this session`;

/** The hero's one prompt. */
export const PROMPT = `Add a one-line comment above the normalise function in ${FIXTURE.edited} saying what it does. Edit only that file and run nothing.`;

/**
 * What the session card's shot starts from: two classes, one with a
 * method nothing uses, a script that uses the rest and a test. The unused
 * method is not in the class that gets a new one: there it would read as renamed. Written into the worktree and scanned
 * before the session begins, so the session finds them there.
 */
export const PLANT = {
    "src/Invoice/Invoice.php": `<?php

declare(strict_types=1);

namespace Knossos\\Invoice;

final class Invoice
{
    public function __construct(
        private readonly string $number,
        private readonly \\DateTimeImmutable $issuedAt,
    ) {}

    public function dueAt(): \\DateTimeImmutable
    {
        return $this->issuedAt->modify("+30 days");
    }

    public function title(): string
    {
        return "Invoice " . $this->number;
    }
}
`,
    "src/Invoice/InvoiceNumber.php": `<?php

declare(strict_types=1);

namespace Knossos\\Invoice;

final class InvoiceNumber
{
    public static function next(string $last): string
    {
        return substr($last, 0, 5) . sprintf("%03d", (int) substr($last, 5) + 1);
    }

    public static function fromOldSystem(string $number): string
    {
        return "2025-" . str_pad($number, 3, "0", STR_PAD_LEFT);
    }
}
`,
    "tools/invoice-due.php": `<?php

declare(strict_types=1);

require __DIR__ . "/../vendor/autoload.php";

$number = Knossos\\Invoice\\InvoiceNumber::next($argv[1]);
$invoice = new Knossos\\Invoice\\Invoice($number, new DateTimeImmutable($argv[2]));
echo $invoice->title(), " ", $invoice->dueAt()->format("Y-m-d"), "\\n";
`,
    "tests/phpunit/Invoice/InvoiceTest.php": `<?php

declare(strict_types=1);

namespace Knossos\\Tests\\Phpunit\\Invoice;

use Knossos\\Invoice\\Invoice;
use PHPUnit\\Framework\\TestCase;

final class InvoiceTest extends TestCase
{
    public function testAnInvoiceIsDueAfterThirtyDays(): void
    {
        $invoice = new Invoice("2026-001", new \\DateTimeImmutable("2026-12-01"));

        self::assertSame("2026-12-31", $invoice->dueAt()->format("Y-m-d"));
    }
}
`,
};

/** The session card's one prompt: it takes the unused method out and leaves a new one nothing uses or tests yet. */
export const CARD_PROMPT =
    "Nothing uses the fromOldSystem method in src/Invoice/InvoiceNumber.php any more, I checked: remove it, and add a reminderText method to src/Invoice/Invoice.php that returns a one-line payment reminder. Edit only those two files and run nothing.";

/** Both on screen, in either order: the Hubs list marked on `name`, and the detail beside it, drawn at its own height. */
const hubBeside = (name) =>
    String.raw`^(?=[\s\S]*${marked(name)})(?=[\s\S]*DEPENDENCIES +used by)`;

const hubDetail = (theme) =>
    pane(
        theme === "light" ? "hubs-detail-light" : "hubs-detail",
        [
            // The list loaded first: a `j` pressed before it is lost, and the marker stops short.
            press("2", marked(FIXTURE.firstHub)),
            ...Array.from({ length: FIXTURE.hubRank - 1 }, (_, i) =>
                press("j", markedRow(i + 1)),
            ),
            wait("hub detail", hubBeside(FIXTURE.hub), { fixture: "hub" }),
        ],
        { size: SIZES.wide, theme },
    );

/** The session card with something on both sides. */
export const CARD_FILLED = String.raw`^(?=[\s\S]*THIS SESSION)(?=[\s\S]*\bworse\b)(?=[\s\S]*\bbetter\b)`;

export const SHOTS = {
    hero: {
        size: SIZES.hero,
        theme: "dark",
        gif: true,
        maxMs: HERO_MAX_MS,
        // One model turn, kept to the worktree: only Read and Edit exist, and edits are accepted.
        claude: ["--tools", "Read,Edit", "--permission-mode", "acceptEdits"],
        steps: [
            ...ready,
            { do: "roll" },
            hold(250),
            ...openPane(PANE[SIZES.hero[0]]),
            hold(500),
            // The list loaded first: a `j` pressed before it is lost, and the marker stops short.
            press("2", marked(FIXTURE.firstHub)),
            ...Array.from({ length: FIXTURE.hubRank - 1 }, (_, i) =>
                press("j", markedRow(i + 1)),
            ),
            wait("hub marked", marked(FIXTURE.hub), { fixture: "hub" }),
            hold(500),
            press("4"),
            wait("cycle drawn", lit(FIXTURE.cycleDrawn), {
                fixture: "cycleDrawn",
            }),
            hold(500),
            press("3"),
            // The marked boundary's card: drawn under the map and beside the list alike.
            wait("boundaries", String.raw`depends on`),
            hold(500),
            ...openHub(110),
            press("End"),
            wait("rings", String.raw`◉ ${lit(FIXTURE.hub)}`, {
                fixture: "hub",
            }),
            hold(500),
            // The prompt gets the keyboard back for the model turn: typed into the pane, its letters would be keys.
            { do: "focus", prompt: true },
            {
                do: "submit",
                expect: PROMPT,
                steps: [{ do: "type", text: PROMPT, delayMs: 60, words: true }],
            },
            // The turn's note: the band over the prompt sums up what the edit reaches.
            wait("note on the turn", String.raw`knossos · \d+ files? →`, {
                timeoutMs: 180000,
                lapse: 8,
            }),
            press("b", String.raw`depends on`),
            press("Home"),
            press("6", String.raw`± CHANGES THIS SESSION`),
            wait("change listed", marked(FIXTURE.edited), {
                timeoutMs: 60000,
                fixture: "edited",
            }),
            press("o"),
            // The diff stands under the file's history and dependents.
            wait("file detail", FILE_LOADED),
            press("End"),
            wait("diff", String.raw`CHANGED SINCE THE SESSION BEGAN`),
            hold(500),
            { do: "cut" },
            wait("turn over", String.raw`esc to interrupt`, {
                absent: true,
                timeoutMs: 180000,
            }),
            // Changes with the turn's own edit in it, so the still shows a change from this session:
            // wide enough for the list with the marked file's detail and diff beside it.
            { do: "resize", size: SIZES.wide },
            { do: "focus" },
            { do: "widen", columns: PANE[SIZES.wide[0]] },
            press("b", String.raw`± CHANGES THIS SESSION`),
            wait(
                "change and its diff",
                String.raw`${marked(FIXTURE.edited)}[\s\S]*CHANGED SINCE THE SESSION BEGAN`,
                { timeoutMs: 60000, fixture: "edited" },
            ),
            wait("from this session", THIS_SESSION, { timeoutMs: 60000 }),
            wait("fresh", String.raw`◍ live`, { timeoutMs: 60000 }),
            still("changes-diff"),
            // The band takes the turn's figures once the turn is over; it shows with the pane shut.
            { do: "resize", size: SIZES.hero },
            { do: "focus", prompt: true },
            knossosCommand,
            wait("band", String.raw`knossos · `, { timeoutMs: 120000 }),
            still("band"),
        ],
    },
    overview: pane("overview", [
        wait("overview", String.raw`CROSS-BOUNDARY FLOWS`),
    ]),
    // The Overview's session card after a turn that made one thing better and one worse.
    "session-card": {
        size: SIZES.doc,
        theme: "dark",
        plant: PLANT,
        claude: ["--tools", "Read,Edit", "--permission-mode", "acceptEdits"],
        steps: [
            ...ready,
            ...openPane(PANE[SIZES.doc[0]], false),
            // The findings the session began with are kept as the first dashboard lands.
            wait("overview", String.raw`CROSS-BOUNDARY FLOWS`),
            hold(15000),
            { do: "focus", prompt: true },
            {
                do: "submit",
                expect: CARD_PROMPT,
                steps: [{ do: "type", text: CARD_PROMPT }],
            },
            wait("card filled", CARD_FILLED, { timeoutMs: 300000 }),
            wait("turn over", String.raw`esc to interrupt`, {
                absent: true,
                timeoutMs: 180000,
            }),
            still("session-card"),
        ],
    },
    "overview-light": pane(
        "overview-light",
        [wait("overview", String.raw`CROSS-BOUNDARY FLOWS`)],
        { theme: "light" },
    ),
    "hubs-detail": hubDetail("dark"),
    "hubs-detail-light": hubDetail("light"),
    cycles: pane("cycles", [
        press("4", String.raw`ALL CYCLES|CYCLES +largest`),
        wait("cycle drawn", lit(FIXTURE.cycleDrawn), { fixture: "cycleDrawn" }),
    ]),
    boundaries: pane("boundaries", [
        press("3", String.raw`BOUNDARY +COMPS`),
        wait("boundaries", lit(FIXTURE.boundaryPair), {
            fixture: "boundaryPair",
        }),
    ]),
    branch: pane(
        "branch",
        [
            press("7", String.raw`⎇ `),
            // Not the head card's title: it is drawn while the comparison still loads. The verdict is drawn with it.
            wait("branch", String.raw`✓ no new cycles|\d+ things? to look at`, {
                timeoutMs: 60000,
            }),
        ],
        { size: SIZES.wide, base: true },
    ),
    issues: pane("issues", [
        press("5", String.raw`POLICY VIOLATIONS`),
        wait("over budget", lit(FIXTURE.overBudget), { fixture: "overBudget" }),
    ]),
    churn: pane("churn", [
        press("8", String.raw`CHURN`),
        wait("churn", String.raw`CHURN HOTSPOTS`),
    ]),
    notes: pane("notes", [
        press("9", String.raw`NOTES`),
        wait("notes", String.raw`[1-9][\d,]* notes?\b`),
    ]),
    // Down to the rules, with God classes folded away, the policies opened and one of them marked.
    config: pane("config", [
        press("0", String.raw`CONFIG`),
        wait("config", String.raw`max_files`),
        ...Array.from({ length: 10 }, () => press("j")),
        wait("at god classes", marked("God classes")),
        press("o"),
        press("j", marked("Quality budgets")),
        ...Array.from({ length: 11 }, () => press("j")),
        press("j", marked("policies")),
        press("o"),
        press("j", String.raw`▎ +\S+ may (?:not|only) use`),
    ]),
    finder: pane("finder", find(FIXTURE.hubLetters, "hub")),
    route: pane("route", [
        ...find(FIXTURE.routeFrom, "routeFrom"),
        { do: "send", keys: ["Enter"], until: "BLAST RADIUS" },
        press("p", String.raw`Route from`),
        { do: "focus", field: true },
        { do: "type", text: FIXTURE.hub },
        wait("target found", marked(FIXTURE.hub), { fixture: "hub" }),
        { do: "send", keys: ["Enter"] },
        wait("route drawn", String.raw`ROUTE(?: \d+)? +\d+ hops?`),
    ]),
    rings: pane("rings", [
        ...openHub(),
        press("End"),
        wait("rings", String.raw`◉ ${lit(FIXTURE.hub)}`, { fixture: "hub" }),
    ]),
    // The terminal pane on the Hubs tab, on a terminal that tells its background: the pane lies on it.
    terminal: {
        kind: "terminal",
        size: SIZES.terminal,
        theme: "dark",
        steps: [
            wait("pane open", String.raw`Overview\s+Hubs\s+Boundaries`, {
                timeoutMs: 90000,
            }),
            {
                do: "send",
                keys: ["2"],
                until: marked(FIXTURE.firstHub),
                untilMs: 60000,
            },
            wait("hub detail", hubBeside(FIXTURE.firstHub), {
                fixture: "firstHub",
            }),
            still("terminal"),
        ],
    },
    "web-overview": {
        kind: "browser",
        size: [1440, 1360],
        theme: "dark",
        match: String.raw`CROSS-BOUNDARY FLOWS`,
        still: "overview",
    },
    "note-on-detail": pane("note-on-detail", [
        ...openHub(),
        press("End"),
        press("m", String.raw`Enter checks it with knossos`),
        { do: "focus", field: true },
        {
            do: "type",
            text: "Every MCP answer is built here; change its shape and every tool's output changes.",
        },
        { do: "send", keys: ["Enter"], until: String.raw`record` },
        press("y"),
        wait("note recorded", String.raw`Record this note`, { absent: true }),
        // Recording the note draws the detail again from its top.
        hold(1500),
        wait("rings again", RINGS_LOADED),
        press("End"),
        wait("note kept", String.raw`change the note`),
    ]),
};
