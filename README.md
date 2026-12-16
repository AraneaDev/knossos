<div align="center">

# Knossos

<img src="web/public/icon.svg" width="56" alt="">

**Know what depends on your code.**

[Install](#install) · [Documentation](https://knossos.aranea.dev/) · [Tool page](https://aranea.dev/tools/knossos)

[![Release](https://img.shields.io/github/v/release/AraneaDev/knossos?label=release)](https://github.com/AraneaDev/knossos/releases)
[![Tool page](https://img.shields.io/badge/tool%20page-aranea.dev-0b7285)](https://aranea.dev/tools/knossos)
[![CI](https://img.shields.io/github/actions/workflow/status/AraneaDev/knossos/quality.yml?label=CI)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FAraneaDev%2Fknossos%2Fgh-pages%2Fcoverage.json)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![License](https://img.shields.io/github/license/AraneaDev/knossos?label=license&color=yellow)](LICENSE)
[![Language](https://img.shields.io/github/languages/top/AraneaDev/knossos)](https://github.com/AraneaDev/knossos)
[![Last commit](https://img.shields.io/github/last-commit/AraneaDev/knossos?label=last%20commit)](https://github.com/AraneaDev/knossos/commits/main)
[![Conventional Commits](https://img.shields.io/badge/commits-conventional-fe5196?logo=conventionalcommits&logoColor=white)](https://www.conventionalcommits.org/)
[![MCP Observatory](https://mcpobservatory.com/servers/github:AraneaDev/knossos/badge.svg)](https://mcpobservatory.com/servers/github:AraneaDev/knossos/security)

</div>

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

## Read the evidence

The scanner reads source without running project code or tests. Inferred relationships
carry confidence and origin labels. A path from a test to a component tells you the test
reaches it. Check the assertions to see what the test actually verifies.

- [Follow a worked scan](https://knossos.aranea.dev/get-started/first-scan)
- [Find stale mocks and weak assertions](https://knossos.aranea.dev/guides/test-fidelity)
- [Connect Codex or another MCP client](https://knossos.aranea.dev/agents/clients)
- [Browse the CLI](https://knossos.aranea.dev/reference/cli) or [MCP tools](https://knossos.aranea.dev/reference/mcp-tools)
- [Update Knossos](https://knossos.aranea.dev/operate/updating)

[License](LICENSE) · [Changelog](CHANGELOG.md)
