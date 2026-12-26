# Updating Knossos

How do I move an installed Knossos to a newer release, undo that, and what does
the update notice send over the network? This page covers a release installed
with `install.sh`, in native or container mode, and a checkout.

## Coordinated major upgrade

Version 2 analytical JSON and pane format 2 ship together in a breaking major
release. Upgrade the CLI, MCP server, Claude Code plugin, terminal and web
hosts, and installed agent skills together. Restart running hosts and reconnect
clients. Update custom parsers using the [field map](../agents/agent-integration.md#migrating-analytical-answers-to-version-2).
An incompatible live result prompts an upgrade. A format-1 dashboard picture
is ignored and rebuilt on the next read. Existing scans and notes remain in
place. The scanner protocol, graph bundles and CLI exit codes are unchanged.

Before upgrading, record the installed version and back up the data directory.
Verify the rebuilt dashboard and check that existing notes are readable.
If validation fails, use `knossos self-update --rollback` and restore the
matching skills and hosts together. Restart them and reconnect both clients.
Rollback leaves database migrations in place. Keep the backup until you have
checked the previous version against your data.

The [final readiness check](../../tools/eval/WORKFLOWS.md#final-readiness)
requires live client trials, repository validation and paired performance
measurements on the final revision. Merge and release each require owner approval.

## Update to the latest release

```sh
knossos self-update
```

It looks up the newest release, installs it beside the current one, checks it,
and switches to it:

```text
Updated Knossos from <old> to <new>.
A running Claude Code session keeps the previous release loaded until you restart it.
```

When you are already on the newest release it says
`Knossos <version> is already the latest version.` and changes nothing.

In native mode it downloads the tarball for your platform and checks it against
the release's `SHA256SUMS`. The new release must answer `version` with its own
version before anything points at it. A failure at any step puts the link, `install.json`
and the launcher back as they were.

`--version=V` installs that release instead of the newest, including an older
one. `--json` prints the result as JSON. `--check`, `--rollback` and
`--version` cannot be combined.

### What gets replaced

- **The release**: the code, in `versions/<version>` in native mode, or the
  image in container mode.
- **The launcher**: `~/.local/bin/knossos` is rewritten from the new release,
  and keeps pointing at the same install directory.
- **The plugin**: rewritten in place, in the directory Claude Code already has
  registered, so the registration stays valid. An install made with
  `--no-plugin` has no plugin, and stays that way.

What does not change is the graph. Your scans, notes and annotations stay in
the data directory. A new release applies its own pending migrations to the
database the first time it opens it, and `--rollback` does not undo them: an
older release on a newer database opens it, and `knossos doctor` reports the
difference as a warning on the migrations check.

When the release came with a plugin, the update starts the migrations in the
background. The release after 2.2.0 shortens every id in the graph, which
rewrites most of the file: seconds for a small graph, several minutes for one of
a few gigabytes. It needs free disk space of about the size of the database.
Until it is done, other Knossos commands say that the database is being updated;
reconnect an MCP server that stopped for that reason. Ids you kept from before
still work.

In an install without a plugin, and with `KNOSSOS_NO_WARM=1` in the environment,
nothing runs in the background and the first command does the work. With a large graph, run `knossos list-projects`
in a terminal before you start a session.

Run `knossos maintain-database vacuum --execute`
afterwards to make the file smaller.

After that migration, 2.2.0 and older can read the graph and cannot scan into it.
A session or watcher that still runs an older version fails to scan until you
restart it, over MCP with a general database error.
Copy the database first if you may want to go back.

Restart Claude Code after an update. The MCP server and a running watcher keep
the code they started with, and so does a running session.

An update leaves a release in place while a server or watcher still runs from it.
The next update removes it once nothing does.

### In container mode

Container mode is [experimental](container-mode.md#experimental), and a real
update between two published images has not been tried yet. The update is
carried out by the launcher on the host, never inside a
container, because code in a container cannot replace its own image. It pulls
`ghcr.io/araneadev/knossos:<version>`, checks that the image starts and passes
`doctor`, and records it in `install.json` by digest. Then it stops the running
containers of this installation, so the next call starts one from the new
image, and rewrites the launcher and the plugin out of that image. It stops
them again once `install.json` names the new image, in case a call started one
from the old image in between, and a call that finds the image changed while
it started its container removes that container and asks you to run the
command again. It needs the Docker or Podman daemon running. One previous image
is kept for a rollback and the one before it is removed.

Everything an update changes lies in the install directory
(`~/.local/share/knossos` unless you installed with `--install-dir`), and the
update runs the helper kept there, `container-update`, which came out of the
image last switched to. The install directory itself never moves, so the
plugin directory Claude Code registered, `<install dir>/plugin`, and the inode
the launcher pins stay the same. The graph directory is not touched. Before
the helper runs, the launcher checks that no running container of another
Knossos installation can write the install directory, and refuses otherwise.

Stopping a container ends what runs in it. A call in flight during an update
fails, and so does one during `knossos stop`: a scan stops part way, and a
running `knossos serve` or watcher ends, and Claude Code then shows the MCP
server as disconnected. A scan cut off this way leaves the last complete graph
in place. Update when nothing is running, and restart Claude Code afterwards,
which an update needs anyway.

If the plugin step of an update fails, the plugin is put back as it was, with
`install.json` and the launcher.

Release images carry version tags only, never `latest`: an update pulls the
version it found.

## Check without updating

```sh
knossos self-update --check
```

It looks up the newest release and says whether it is newer, and changes
nothing:

| Exit status | Meaning                                                                                                |
| ----------- | ------------------------------------------------------------------------------------------------------ |
| `0`         | You are on the latest release: `Knossos <version> is the latest version.`                              |
| `10`        | A newer release exists: `Knossos <latest> is available (you have <current>): run knossos self-update.` |
| `2`         | Native mode: the lookup failed, and an error line says why.                                            |
| `1`         | Container mode: the lookup failed: `knossos: could not look up the latest release`.                    |

With `--json` the answer is an object with `current`, `latest` and `update`.

In container mode the check runs on the host, in the update helper, and what
curl or wget printed about the failure comes before that line.
In native mode `--check --quiet`, the background form, prints nothing and
exits `0` whatever happens. In container mode a failed lookup still exits `1`,
with curl's or wget's message on stderr. The session hook discards the output
and ignores the status.

## Roll back

```sh
knossos self-update --rollback
```

Every update keeps the release it replaced, and `--rollback` switches back to
it: `Rolled back from <version> to <previous>.` It needs no network in native
mode. Without a previous release it says
`There is no previous version to roll back to`. In container mode it also needs
the previous image to still be on the host, and if it is gone it says so and
tells you to install a version with `knossos self-update --version=V`.

A second `--rollback` goes forward again, to the release you rolled back from,
as long as that one is the kept previous release.

## The update notice

At the start of a session the [session brief](../claude-code/session-brief.md)
carries one more line when a newer release is known:

```text
knossos <new> is available (you have <old>): run knossos self-update
```

The brief never waits for the network. It reads a small cached answer,
`update-check.json` in the install directory, which a background call refreshes
after the brief is out. In container mode the container reads it there through
the read-only mount of the install directory. A checkout never shows the line.

### What the update check sends

The background call is `knossos self-update --check --quiet`, started by the
session hook, detached, bounded in time and silent on every failure. It looks
at most once every four hours. The attempt is recorded before the request is made, so an
offline host does not try again at every session start.

A look is one GET request to GitHub's releases API,
`https://api.github.com/repos/AraneaDev/knossos/releases/latest`, with two
headers added to what any HTTP client sends:

- `User-Agent: knossos-self-update`
- `Accept: application/vnd.github+json` (in native mode with
  `application/octet-stream` added)

No cookie, no authorization, no referer, and nothing about you, the host or the
project. GitHub sees the request and your IP address, as with any request. The
answer's release tag is the only thing kept.

Turn it off with `KNOSSOS_NO_UPDATE_CHECK=1` in the environment Claude Code
runs the hooks in. Then the hook makes no request and the brief shows no
notice. `knossos self-update` and `knossos self-update --check` typed by you
still work.

`KNOSSOS_RELEASE_BASE` points the lookup and the downloads at another origin: a
releases URL, or a directory that holds the tarballs and `SHA256SUMS`.

## What the checksums guarantee

Every release carries a `SHA256SUMS` file, and the installer and `self-update`
check the tarball against it. That guards against a corrupted or truncated
download. It comes from the same origin as the tarball, so it does not protect
against a compromised origin. Releases are not signed yet.

## Update a checkout

A checkout is updated with git, and `knossos self-update` refuses with
`This is a source checkout: update it with git pull.`

```sh
git pull
tools/install
```

Run `tools/install` again after every pull: it installs new worker
dependencies and rebuilds the Rust worker, whose binary is git-ignored. Then
rewrite the plugin with the data directory you installed it with, as
[the plugin guide](../claude-code/plugin.md#update) describes.
