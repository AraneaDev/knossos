<div align="center">

# Knossos

<img src="web/public/icon.svg" width="56" alt="">

**Know what depends on your code.**

[Install](#install) · [Documentation](https://araneadev.github.io/knossos/) · [Tool page](https://aranea.dev/tools/knossos)

[![Release](https://img.shields.io/github/v/release/AraneaDev/knossos?label=release)](https://github.com/AraneaDev/knossos/releases)
[![CI](https://img.shields.io/github/actions/workflow/status/AraneaDev/knossos/quality.yml?label=CI)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)
[![Coverage](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FAraneaDev%2Fknossos%2Fgh-pages%2Fcoverage.json)](https://github.com/AraneaDev/knossos/actions/workflows/quality.yml)

</div>

Knossos builds a local dependency graph from PHP, JavaScript, TypeScript, Python and Rust.
Follow a relationship back to its file and line, inspect the impact of an edit, or ask your
agent to find tests that still stub a method you removed.

![Knossos in Claude Code showing the dependents of ResultEnvelope and the diff after an edit](docs/images/claude-code/hero.gif)

## Install

**Pre-release.** Run the [release installer](https://github.com/AraneaDev/knossos/releases)
from the project you want to scan. It adds a launcher to `~/.local/bin`, allows this project,
installs the Claude Code plugin and registers the MCP server at user scope.

The native installer checks for PHP 8.3+ with mbstring, PDO, PDO SQLite, tokenizer and FFI,
Node 24+, Python 3.11+, Git, `tar` and either `sha256sum` or `shasum`.
See [installation](https://araneadev.github.io/knossos/get-started/installation) for the
experimental container option and help with missing dependencies.

```sh
curl -fsSL https://github.com/AraneaDev/knossos/releases/latest/download/install.sh | sh
```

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

- [Follow a worked scan](https://araneadev.github.io/knossos/get-started/first-scan)
- [Find stale mocks and weak assertions](https://araneadev.github.io/knossos/guides/test-fidelity)
- [Connect Codex or another MCP client](https://araneadev.github.io/knossos/agents/clients)
- [Browse the CLI](https://araneadev.github.io/knossos/reference/cli) or [MCP tools](https://araneadev.github.io/knossos/reference/mcp-tools)
- [Update Knossos](https://araneadev.github.io/knossos/operate/updating)

[License](LICENSE) · [Changelog](CHANGELOG.md)
