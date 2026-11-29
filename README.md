<div align="center">

# Knossos

**The labyrinth mapped once: on screen beside Claude Code, and in the notes your agent reads while it works.**

**[Documentation](https://araneadev.github.io/knossos/)** · [Install](https://araneadev.github.io/knossos/get-started/installation) · [First scan](https://araneadev.github.io/knossos/get-started/first-scan) · [The pane](https://araneadev.github.io/knossos/claude-code/pane/) · [MCP tools](https://araneadev.github.io/knossos/reference/mcp-tools)

[![Release](https://img.shields.io/github/v/release/AraneaDev/knossos?label=release)](https://github.com/AraneaDev/knossos/releases)
[![Tool page](https://img.shields.io/badge/tool%20page-aranea.dev-0b7285)](https://aranea.dev/tools/knossos)
[![CI](https://img.shields.io/github/actions/workflow/status/AraneaDev/knossos/quality.yml?label=CI)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FAraneaDev%2Fknossos%2Fgh-pages%2Fcoverage.json)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![License](https://img.shields.io/github/license/AraneaDev/knossos?label=license&color=yellow)](LICENSE)
[![Language](https://img.shields.io/github/languages/top/AraneaDev/knossos)](https://github.com/AraneaDev/knossos)
[![Last commit](https://img.shields.io/github/last-commit/AraneaDev/knossos?label=last%20commit)](https://github.com/AraneaDev/knossos/commits/main)
[![Conventional Commits](https://img.shields.io/badge/commits-conventional-fe5196?logo=conventionalcommits&logoColor=white)](https://www.conventionalcommits.org/)
[![MCP Observatory](https://mcpobservatory.com/servers/github:AraneaDev/knossos/badge.svg)](https://mcpobservatory.com/servers/github:AraneaDev/knossos/security)
[![Status](https://img.shields.io/badge/status-in%20development-orange)](#installation)

</div>

> **Knossos** (Κνωσός) is the Bronze Age palace at the heart of Minoan Crete, a complex so
> sprawling that Greek myth remembered it as the Labyrinth: the maze Daedalus built for the
> Minotaur, which no one could navigate without a thread to follow back out. Ariadne handed
> Theseus that thread.

**TL;DR:** Knossos scans a repository into a local graph of its components and the
relationships between them, each with the file and line that proves it. In Claude Code,
`/knossos` opens that graph as a live pane beside your session, and the agent gets a short note
at the moment it reads, edits or commits a file that matters: how much depends on it, which
rules bind it, and which tests reach it. The same graph answers 45 MCP tools and a CLI, for
Claude Code, Codex or any MCP client.

Facts that static analysis cannot prove are labelled with their confidence and origin.
Nothing in the scan installs dependencies, imports a module or boots a framework.

> **Status:** pre-release. Knossos is not published to Packagist. Each release publishes
> tarballs on [GitHub](https://github.com/AraneaDev/knossos/releases) and a container image on
> `ghcr.io/araneadev/knossos`, tagged with the version and never `latest`. The
> [installer](#installation) installs the tarball natively, and the image only with
> `--mode=container`; installing from a checkout is for developing Knossos. Image names such as `knossos:dev` are built locally by you.

---

![Claude Code with the Knossos pane: /knossos opens it, Hubs, Cycles and Boundaries pass by, the finder opens ResultEnvelope's blast radius, then a one-line edit to hooks/lib/paths.ts, the band summing up what it reaches, and its diff on the Changes tab](docs/images/claude-code/hero.gif)

A Claude Code session: `/knossos` opening the pane, a walk through its
tabs and a search, then an edit, the band summing up the change, and its diff in Changes.

## Features

- **The pane**: `/knossos` opens the project's architecture beside your session on nine tabs
  (Overview, Hubs, Boundaries, Cycles, Issues, Changes, Branch, Churn and Notes), with a detail
  for every component and file, its blast radius as rings, and the route between any two
  components
- **The terminal pane**: `knossos` opens the same workspace fullscreen in your terminal, in a
  tmux split or a terminal of its own
- **The web client**: `knossos web` opens the same architecture workspace in your browser,
  with keyboard navigation, search, diffs and notes, without a Claude Code session
- **The band**: after a turn that edited files, one line above the prompt says how far the
  change reaches: the files, their dependents, the tests that reach them, the boundaries hit
- **Notes on components**: facts worth keeping, yours and the agent's, kept across rescans. The
  Notes tab shows them as a tree of where they live, says which went stale, and finds the one
  whose component you forgot. Your note wins over the agent's
- **Messages for the agent**: when the agent reads a heavily depended-on or policed file, edits
  one, ends a turn or makes a commit, it gets one short line about what that file or change
  carries. Each is said once and never blocks a tool call
- **45 MCP tools**: impact analysis, call sites, flows between components, cycles, hubs,
  dead-code candidates, untested code, change review, test impact, test fidelity, one file's
  context, snapshots and trends.
  Every tool except `server_info` has an equivalent CLI command
- **Test fidelity**: the project's tests are read as facts and judged against the code: test
  doubles that stub members the code no longer has, take the wrong arguments or return a type
  it refuses, assertions that cannot fail or echo a mock, tests that check only their doubles,
  and fixtures that no longer fit their type, in TypeScript, PHP, Python and Rust. The scan
  judges the cheap checks, tells the model the definite findings and lists warnings with them
  in the pane; `audit_tests`, `verify_test_doubles`, `check_fixtures`, `synthesize_mock` and
  `list_test_rules` answer the rest on request. The tests are never run, and the `testChecks`
  setting turns the model's part off. See [test fidelity](https://araneadev.github.io/knossos/guides/test-fidelity)
- **Evidence on every fact**: each relationship points back to a file and a line, and a path is
  only as confident as its weakest edge
- **4 languages**: PHP (with Laravel, Livewire and Symfony), TypeScript and JavaScript, Python and Rust,
  reconciled into one graph for a mixed repository
- **Architecture rules and budgets**: boundary policies that say which part may depend on
  which, and quality budgets checked against a reviewed baseline, with SARIF for CI
- **A live watcher**: one per project, shared by your sessions, rescans as files change, so the
  pane and the messages follow edits made by anyone
- **Session brief and routing skill**: each session starts knowing whether the graph is fresh,
  the project's rules and recorded notes, and which questions to bring to the graph
- **Safety model**: scanning never runs project code, the server reads only allowed roots, and
  a failed scan never replaces the last good graph

## Installation

```sh
curl -fsSL https://github.com/AraneaDev/knossos/releases/latest/download/install.sh | sh
```

Run it from the project you want to scan first. It downloads the latest release, checks it
against the release's `SHA256SUMS`, writes a `knossos` launcher to `~/.local/bin`, allows the
current project, installs the Claude Code plugin and registers the MCP server. It runs Knossos
natively, which needs PHP 8.3 or newer with the mbstring, PDO, PDO SQLite, tokenizer and FFI extensions,
Node 24 or newer, Python 3.11 or newer, Git, `tar` and `sha256sum` or `shasum`. When something is
missing, it stops before it writes anything, lists what is missing, and names the two ways out:
install it, or run the installer with `--mode=container`, which is experimental and needs Docker
or Podman. [Installation](https://araneadev.github.io/knossos/get-started/installation) covers what it checks and how to
choose a mode, and
[Updating](https://araneadev.github.io/knossos/operate/updating) covers `knossos self-update`.

Start a new session. The brief appears at its start, and `/knossos` opens the pane.

### From a checkout

To develop Knossos, or to run it from source, you need PHP 8.3 or newer with JSON, mbstring, PDO
PDO SQLite, tokenizer and FFI, Node 24 or newer, Python 3.11 or newer, Composer 2 and Git. Cargo 1.82 or newer is
optional and adds Rust scanning. Clone the repository, then run the installer from the project
you want to scan first:

```sh
git clone https://github.com/AraneaDev/knossos.git /absolute/path/to/knossos
cd /absolute/path/to/your-project
/absolute/path/to/knossos/tools/install
```

It installs the worker dependencies, creates the data directory `~/.knossos` with a roots file
that allows this project, scans it, and registers the MCP server with Claude Code at user scope.
Re-run it from another project to add that one.

Then install the plugin, which carries the pane, the messages, the session brief and the routing
skill. Its hooks run the `knossos` of the checkout that installed the plugin (falling back to
the one on your path), and must read the data directory your server uses:

```sh
ln -s /absolute/path/to/knossos/bin/knossos ~/.local/bin/knossos
knossos install-agent-plugin                                        # preview
knossos install-agent-plugin --data-dir="$HOME/.knossos" --execute
```

- **Codex or another MCP client**: [Codex and other MCP clients](https://araneadev.github.io/knossos/agents/clients). The
  native pane and the messages are Claude Code hooks; every other client gets the MCP tools
  and can use the [web client](#web-client) to browse the graph.
- **No PHP on the host**: `--mode=container` installs the experimental container mode, which
  keeps what the host trusts in `~/.local/share/knossos` and the graph in `~/.knossos`; see
  [Container mode](https://araneadev.github.io/knossos/operate/container-mode). To run the image by hand instead, see
  [Running Knossos in Docker](https://araneadev.github.io/knossos/operate/container).
- **When it does not start**: [installation pitfalls](https://araneadev.github.io/knossos/get-started/installation#installation-pitfalls),
  such as an unpinned data directory that gives the server and the plugin two different graphs.
- **Updating, removing, or trying the plugin for one session**: [Updating](https://araneadev.github.io/knossos/operate/updating)
  and [the plugin guide](https://araneadev.github.io/knossos/claude-code/plugin).

## Quick start

The installer allowed the project you ran it from. To scan it, or another, start Knossos in it: type `/knossos` in a
Claude Code session there, or run `knossos` in its folder. Starting it is the consent to scan,
so the folder is allowed and scanned for you. A session that only begins never allows or scans
anything. If you prefer to do it by hand, with the data directory the server uses:

```sh
export KNOSSOS_DATA_DIR="$HOME/.knossos"
knossos allow-root /absolute/path/to/project --execute
knossos scan /absolute/path/to/project
```

In a Claude Code session in that project, type `/knossos` to open the pane, then ask the agent a
structural question, such as "what breaks if I change `UserRepository`, and which tests would
tell me?". The routing skill sends it to the graph. A first scan with real output is in
[first scan](https://araneadev.github.io/knossos/get-started/first-scan#a-worked-example).

Outside a session, run `knossos` in the project for the same pane in your terminal, or
`knossos web` for it in your browser.

## The pane

![The Knossos pane's Overview tab beside Claude Code: headline counts, this session, composition by boundary, language and kind, dependency concentration and cross-boundary flows](docs/images/claude-code/overview.png)

Overview: what moved since the last scan, what this session touched, and how dependencies
concentrate.

![The Hubs tab: the most depended-on components with ResultEnvelope marked, and its dependencies drawn beside the list](docs/images/claude-code/hubs-detail.png)

Hubs: the most depended-on components, with the marked one's neighbourhood beside the list.

![The Cycles tab: a 9-member cycle inside Calls in the Rust worker drawn as a loop of boxes, an arrow from each member to the next and a return edge, and below it the list of all ten cycles, each within one type](docs/images/claude-code/cycles.png)

Cycles: each dependency cycle drawn as boxes, from its first member back to the start.

![The Changes tab after a turn edited hooks/lib/paths.ts: the file with its 16 dependents, the tests that reach it nearest first with the command to run them, and its detail with the diff since the session began](docs/images/claude-code/changes-diff.png)

Changes: every file changed since the session began, its dependents, the tests that reach it,
and its diff.

![The Branch tab: a detached checkout twelve commits ahead of main, six things to look at (a new cycle of three and new dependencies across boundaries), and what it changed by boundary with its lines and its dependents](docs/images/claude-code/branch.png)

Branch: whether this branch broke anything against main, then what it changed by boundary.

![The Notes tab: 109 notes as a tree of the boundaries they live in, each in its colour with its count, the one holding the newest note open on its folders and notes, each with its author, first line and date](docs/images/claude-code/notes.png)

Notes: every note on the project, yours and the agent's, by where it lives.

![The finder over the pane: ResultEnv typed, more than 20 matches found with ResultEnvelope marked first](docs/images/claude-code/finder.png)

The finder: `f`, a few letters of a name, and Enter opens that component.

![After a turn that edited hooks/lib/paths.ts, with the pane closed: the band above the prompt reads knossos, 1 file, 16 dependents, 20 tests, as of 22s ago, with details and hide](docs/images/claude-code/band.png)

The band: after a turn that edited files, how far the change reaches, with the pane shut.

Every tab, key and setting is in [the pane guide](https://araneadev.github.io/knossos/claude-code/pane/).

## Terminal pane

Keep the architecture next to your work in a terminal, such as a tmux split:

```sh
cd /path/to/your-project
knossos
```

It is the same nine tabs, drawn in the terminal, with the mouse and the keys of the pane.
`Ctrl-C` quits, and so does `q` unless the pane gives `q` to a press: on a project that
was never scanned, `q` starts the scan. It shares the project's server with `knossos web`, so a browser open
on the same project shows the same pane. See [the terminal guide](https://araneadev.github.io/knossos/guides/terminal-pane)
for the options, the keys and what differs from the browser.

## Web client

Browse your project's architecture in a browser while working in Codex, another editor,
or outside an agent session:

```sh
cd /path/to/your-project
knossos web
```

![The Knossos web client's Overview: a kanji-inspired sigil and dark application frame around the pane, with project stats, composition charts, dependency concentration, cross-boundary flows, complexity hotspots and the files most depended on](docs/images/web-client/overview.png)

The local server opens your browser with the same nine tabs, finder, component and file
details, blast radius, diffs and notes as the native pane. Click a tab or use its number;
press `f` to find a component. The Changes tab follows uncommitted work against the last
commit, without needing a Claude Code session.

Keep the command running while you use the client; `Ctrl-C` stops it. To name another project
or choose a port without opening a browser automatically:

```sh
knossos web /path/to/your-project --port=8123 --no-open
```

Use the printed address, including its token. See [the web client guide](https://araneadev.github.io/knossos/guides/web-pane)
for editor integration, keyboard controls, bookmarks, installing it as an app, and the
differences from the Claude Code pane.

## What your agent gets

Four messages, each one line, each said once at the moment it helps: after a Read of a heavily
depended-on or policed file, after an edit of one the Read missed, at the end of a turn that
edited files (the boundary violations it introduced and the tests that reach its changes), and
after a commit, on what the session's changes leave behind:

```text
knossos: this session's changes carry 1 changed file no test reaches (src/Kernel.php); 1 dependency cycle new since the session began (Router → Kernel). Check them before you push.
```

Before an edit, `file_context` gives one file's boundary and the rules that bind it, its
dependents, the tests that reach it and its latest commits, in one call instead of a grep for
its callers. Every message and its limits are in [messages for the model](https://araneadev.github.io/knossos/claude-code/model-messages).

Over MCP, in any client, the 45 tools answer questions such as:

- What depends, directly or transitively, on `UserRepository`?
- What are the exact call sites of `ScannerClient::scan`?
- How can a checkout request reach invoice generation?
- Which relationships cross a declared boundary policy?
- Which test files exercise the blast radius of this diff?
- Which files and functions does no test reach?
- Which test doubles no longer match the code they stand in for?
- Where would a refunds feature fit the existing structure?

Each group of tools has its own guide, linked from the [docs index](https://araneadev.github.io/knossos/all-pages), and every
schema is in the [MCP tool reference](https://araneadev.github.io/knossos/reference/mcp-tools).

## CLI and CI

Every query is also a CLI command, with `--json` for scripts. A project is named by a path
inside it or by its ID, and the CLI reads the same graph as the server (`~/.knossos` after
`tools/install`):

```sh
knossos impact-analysis . 'App\Billing\Invoice'
knossos review-diff . --base-ref=main --policies=architecture-policies.json
knossos quality-gate . <baseline-snapshot> --budgets=knossos-budgets.json --sarif --json
knossos dead-code .
knossos diagnostics . --severity=error
knossos check-architecture .
knossos watch /absolute/path/to/project
```

Exit code `0` means every evaluated gate passed, `1` that a gate failed, and `2` that the result
could not be evaluated. See [CI and editor integration](https://araneadev.github.io/knossos/operate/ci-editor-integration),
[rules and budgets](https://araneadev.github.io/knossos/guides/architecture-rules), [watch mode](https://araneadev.github.io/knossos/operate/watch-mode)
and the [CLI reference](https://araneadev.github.io/knossos/reference/cli).

## Supported languages

| Language                                         | Extraction                                                                                         | Framework enrichment                                                                                                                                 |
| ------------------------------------------------ | -------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP 8.3 or newer                                 | Declarations, inheritance, calls, construction, types, injection                                   | [Laravel, Livewire](https://araneadev.github.io/knossos/languages/php-laravel), [Symfony](https://araneadev.github.io/knossos/languages/php-symfony) |
| TypeScript/JavaScript                            | Compiler symbol resolution, imports, calls, types, project references, Vue/Svelte/Astro components | [Next.js, NestJS, React, Vue, stores, endpoints](https://araneadev.github.io/knossos/languages/typescript)                                           |
| Python 3.11 or newer                             | Standard-library AST in an isolated interpreter; manifests, packages, calls, routes                | [FastAPI, Django, Flask, Celery](https://araneadev.github.io/knossos/languages/python)                                                               |
| Rust 1.82 or newer, optional on a native install | `syn` parsing; Cargo manifests, cross-file impls, routes; never invokes cargo/rustc                | [Details and limits](https://araneadev.github.io/knossos/languages/rust)                                                                             |

Mixed repositories reconcile into one graph. Other scanners plug in as isolated worker
processes through the [scanner SDK](https://araneadev.github.io/knossos/reference/scanner-sdk).

## Safety model

- Scanning never installs dependencies, executes project code or tests, or boots a framework. Workers are
  supervised and resource-capped, and their output is untrusted until it passes validation.
- The allow-list is a security boundary. `serve` refuses to start without a root, and no MCP tool
  writes the roots file: only the installers, `knossos allow-root --execute`,
  `knossos claim --execute` (which `/knossos` runs when you start it in a folder, and which never
  grants `/` or your home folder without asking) and `knossos move-project --execute` do, so
  widening it stays a deliberate act on disk.
- The database is derived and rebuildable, and source mounts stay read-only.
- The Git-backed tools run `git` with repository-controlled hooks, pagers and drivers forced off.
- MCP stdio is the recommended transport. The loopback-only HTTP profile has its own
  [threat model](https://araneadev.github.io/knossos/operate/http-threat-model).
- A failed scan is never activated: the last complete scan stays the graph you query. See the
  [fault recovery matrix](https://araneadev.github.io/knossos/operate/recovery-matrix).

## Development

One versioned quality profile runs locally, in Git hooks and in CI:

```sh
tools/quality-container fast
tools/quality-container full
```

`fast` covers linting, static analysis, formatting and the whole test suite. `full` adds
security audits, coverage floors, performance budgets, mutation score and supply-chain checks.
See [quality gates](https://araneadev.github.io/knossos/contribute/quality), [how the mod is built](https://araneadev.github.io/knossos/contribute/mod-internals)
and [CONTRIBUTING.md](CONTRIBUTING.md) for the workflow, the Conventional Commit prefixes that
drive releases, and how to add a language scanner.

## Further reading

- [The documentation site](https://araneadev.github.io/knossos/): every page, with search and navigation
- [All pages](https://araneadev.github.io/knossos/all-pages): which page answers which question
- [What a dependency graph finds that your coding agent misses](https://tim-schipper.nl/en/blog/dependency-graph-coding-agents)

## License

[MIT](LICENSE).

## Links

- [Tool page](https://aranea.dev/tools/knossos)
- [Model Context Protocol](https://modelcontextprotocol.io/)
- [Claude Code plugins](https://code.claude.com/docs/en/plugins)
- [Changelog](CHANGELOG.md)

---

Built by [Tim Schipper](https://tim-schipper.nl/en) and released as open source under
[aranea.dev](https://aranea.dev).
