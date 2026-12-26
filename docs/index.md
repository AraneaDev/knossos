---
layout: home
title: Knossos documentation
titleTemplate: false

hero:
    name: Knossos
    text: See what depends on your code
    tagline: Trace a change from a component to its callers and tests. Knossos builds a local graph and shows the file and line behind each connection.
    actions:
        - theme: brand
          text: Install Knossos
          link: /get-started/installation
        - theme: alt
          text: Run a first scan
          link: /get-started/first-scan
---

<script setup>
// The page shows reduced copies made from the screenshots in docs/images (see
// website/.vitepress/theme/images); a press opens the screenshot itself.
import heroAnimation from "./images/claude-code/hero.gif";
import overview from "./images/claude-code/overview.png";
import overviewLight from "./images/claude-code/overview-light.png";
import rings from "./images/claude-code/rings.png";
import route from "./images/claude-code/route.png";
import sessionCard from "./images/claude-code/session-card.png";
import notes from "./images/claude-code/notes.png";
import webClient from "./images/web-client/overview.png";
</script>

<div class="kn-frame">
<img width="2304" height="1004" src="../website/.vitepress/theme/images/hero-overview.webp#gh-dark-mode-only" :data-full="overview" alt="Claude Code with the Knossos pane open beside the session on its Overview tab: headline counts, composition by boundary, language and kind, dependency concentration and cross-boundary flows">
<img width="2304" height="1004" src="../website/.vitepress/theme/images/hero-overview-light.webp#gh-light-mode-only" :data-full="overviewLight" alt="Claude Code in its light theme with the Knossos pane open beside the session on its Overview tab, drawn in that theme's colours">
</div>
<div class="kn-caption">
<span>/knossos opens the pane beside the session. This is the Overview of the Knossos repository.</span>
<a :href="heroAnimation" data-viewer="Claude Code with the Knossos pane: /knossos opens it, the tabs pass by, the finder opens ResultEnvelope's blast radius, then the band sums up a turn">Watch it open (animated, 1.3 MB)</a>
</div>

## What will a change to ResultEnvelope affect?

Open the [first scan](get-started/first-scan.md) and try the example with your own code. In Claude Code, use `/knossos` to open the pane. In Codex or another MCP client, [connect the server](agents/clients.md) to query the same graph.

Start with the blast radius, then follow a route to see why a caller appears. Knossos labels uncertain relationships with their confidence and origin. The scan reads files without installing dependencies or running your project.

<div class="kn-tiles">
<div class="kn-tile">
<h3 class="kn-tile-title"><span aria-hidden="true" class="glyph">±</span>This session</h3>
<img loading="lazy" src="../website/.vitepress/theme/images/session-card.webp" :data-full="sessionCard" alt="The Overview after a turn: one method nothing uses under worse, a removed unused method under better, and the changed functions no test reaches">
<p>What a session made worse and better, and the changed functions no test reaches, updated after each turn.</p>
<a class="kn-more" href="./claude-code/pane/tabs#overview">The session card</a>
</div>
<div class="kn-tile">
<h3 class="kn-tile-title"><span aria-hidden="true" class="glyph">◎</span>Blast radius</h3>
<img loading="lazy" src="../website/.vitepress/theme/images/rings.webp" :data-full="rings" alt="ResultEnvelope's detail: its dependencies, and its blast radius as nested rings one, two and three or more hops out, with the tests that reach each ring">
<p>What a change to one component reaches, ring by ring, and whether a test reaches each ring.</p>
<a class="kn-more" href="./claude-code/pane/details#blast-radius">Details and blast radius</a>
</div>
<div class="kn-tile">
<h3 class="kn-tile-title"><span aria-hidden="true" class="glyph">→</span>Routes</h3>
<img loading="lazy" src="../website/.vitepress/theme/images/route.webp" :data-full="route" alt="A route from ServeCommand::run to ResultEnvelope: the route found, drawn as boxes down the pane with the call and its file and line on each hop">
<p>How one component reaches another, every hop with the file and line it is written at.</p>
<a class="kn-more" href="./claude-code/pane/details#a-route-between-two-components">Routes between components</a>
</div>
<div class="kn-tile">
<h3 class="kn-tile-title"><span aria-hidden="true" class="glyph">✎</span>Notes</h3>
<img loading="lazy" src="../website/.vitepress/theme/images/notes.webp" :data-full="notes" alt="The Notes tab: 109 notes, the two whose component is gone listed first, then a tree of the boundaries they live in, each in its colour with its count, and the marked note in full below">
<p>Facts you and the model keep about components, filed by where they live, with the ones that need you first.</p>
<a class="kn-more" href="./claude-code/pane/notes">Notes on components</a>
</div>
<div class="kn-tile kn-tile-web">
<h3 class="kn-tile-title"><span aria-hidden="true" class="glyph">■</span>In a browser</h3>
<img loading="lazy" src="../website/.vitepress/theme/images/web-client.webp" :data-full="webClient" alt="The web client's Overview, with the Knossos sigil, project statistics, composition charts and dependency views in the browser's dark application frame">
<p>The same pane in a browser tab with <code>knossos web</code>, for one project and no Claude Code session around it.</p>
<a class="kn-more" href="./guides/web-pane">The pane in a browser</a>
</div>
</div>

## Install

Run the installer from a project you want Knossos to scan. It grants access to that folder unless you are in your home directory or the filesystem root. To choose the folders yourself, read the [installation options](get-started/installation.md) first.

```sh
curl -fsSL https://github.com/AraneaDev/knossos/releases/latest/download/install.sh | sh
knossos doctor
```

The native installation needs PHP 8.3 or newer with JSON, mbstring, PDO, PDO SQLite, tokenizer and FFI, plus Node 24, Python 3.11 or newer and Git. If a dependency is missing, the installer stops before writing anything. The [installation guide](get-started/installation.md) also covers experimental container mode with Docker or Podman.

## Where to go next

- [Install Knossos](get-started/installation.md): register it with Claude Code or another MCP client.
- [Scan your first project](get-started/first-scan.md): scan a project, check the result and see what an answer looks like.
- [The pane](claude-code/pane/index.md): open it beside your session and read its tabs.
- [MCP tool reference](reference/mcp-tools.md): what each tool takes and returns.
- [The graph and its evidence](concepts/graph-and-evidence.md): what a scan stores and how far you can trust each fact.
- [All pages](README.md): every page, grouped by the question it answers.
