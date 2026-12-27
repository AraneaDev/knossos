<!-- aranea-top:start -->
<div align="center">

<h1><picture>
  <source media="(prefers-color-scheme: light)" srcset="docs/images/banner-light.svg">
  <img src="docs/images/banner.svg" alt="Knossos: Know what depends on your code." width="100%">
</picture></h1>

[Install](#install) · [Documentation](https://knossos.aranea.dev) · [Tool page](https://aranea.dev/tools/knossos)

[![Release](https://img.shields.io/github/v/release/AraneaDev/knossos?label=release&labelColor=191d26&color=00744a)](https://github.com/AraneaDev/knossos/releases)
[![CI](https://img.shields.io/github/actions/workflow/status/AraneaDev/knossos/quality.yml?branch=main&label=CI&labelColor=191d26)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![License](https://img.shields.io/github/license/AraneaDev/knossos?label=license&labelColor=191d26&color=5b3fe0)](LICENSE)
[![MCP Observatory](https://mcpobservatory.com/servers/github:AraneaDev/knossos/badge.svg)](https://mcpobservatory.com/servers/github:AraneaDev/knossos)

</div>
<!-- aranea-top:end -->

Knossos builds a local dependency graph from PHP, JavaScript, TypeScript, Python and Rust.
Follow a relationship back to its file and line, inspect the impact of an edit, or ask your
agent to find tests that still stub a method you removed.

![Knossos in Claude Code showing the dependents of ResultEnvelope and the diff after an edit](docs/images/claude-code/hero.gif)

## Install

Run the [release installer](https://github.com/AraneaDev/knossos/releases/latest)
from the project you want to scan. It adds a launcher to `~/.local/bin`, allows this project,
installs the Claude Code plugin and registers the MCP server at user scope.

The native installer checks for PHP 8.3+ with mbstring, PDO, PDO SQLite, tokenizer and FFI,
Node 24+, Python 3.11+, Git, `tar` and either `sha256sum` or `shasum`.
See [installation](https://knossos.aranea.dev/get-started/installation) for the
experimental container option and help with missing dependencies.

```sh
curl -fsSL https://github.com/AraneaDev/knossos/releases/latest/download/install.sh | sh
```

Run `knossos version` to check the installed version and `knossos doctor` to
verify the runtime. To preview the installation first, replace `| sh` above
with `| sh -s -- --dry-run`. For a CLI-only installation without Claude Code
or MCP registration, use `| sh -s -- --no-plugin`.

## Trace a change

Start a new Claude Code session in the project and type `/knossos`. Opening the pane
authorizes the scan. Search for a component you maintain and open its blast radius.
The rings show which components depend on it. Pick one to inspect the connection.

Try asking your agent, “If I change this component’s return type, which callers should
I review and which tests reach them?”

Outside Claude Code, run `knossos` in the project for the terminal pane or `knossos web`
for the browser. Opening Knossos in another project allows and scans that project too.

The pane's Config tab lists every limit, rule and quality budget of the project, says what
each one does, and shows the exact change before it saves one to `knossos.json`.

## See what a session left behind

After each turn that changed code, the pane compares the graph with the one the session
started from. The card lists what got worse, such as a new dependency cycle or a method
nothing uses, what got better, and which changed functions no test reaches. The comparison
runs in the background and sends nothing to Claude.

![The Overview after a turn: one method nothing uses under worse, a removed unused method under better, and the changed functions no test reaches](docs/images/claude-code/session-card.png)

## Read the evidence

The scanner reads source without running project code or tests. Inferred relationships
carry confidence and origin labels. A path from a test to a component tells you the test
reaches it. Check the assertions to see what the test actually verifies.

- [Follow a worked scan](https://knossos.aranea.dev/get-started/first-scan)
- [Find stale mocks and weak assertions](https://knossos.aranea.dev/guides/test-fidelity)
- [Connect Codex or another MCP client](https://knossos.aranea.dev/agents/clients)
- [Browse the CLI](https://knossos.aranea.dev/reference/cli) or [MCP tools](https://knossos.aranea.dev/reference/mcp-tools)
- [Update Knossos](https://knossos.aranea.dev/operate/updating)

<!-- aranea-end:start -->

---

[Documentation](https://knossos.aranea.dev) · [Changelog](CHANGELOG.md) · [Contributing](CONTRIBUTING.md) · [License](LICENSE)

See the other [Aranea tools](https://aranea.dev/tools).

<!-- aranea-end:end -->
