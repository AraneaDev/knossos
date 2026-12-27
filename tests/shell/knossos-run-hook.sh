#!/bin/sh
# The mod's wrapper must be silent on every failure, say so when it refuses a
# call, and pass JSON through.
set -u
# shellcheck source=tests/shell/lib/scratch.sh
. "$(dirname -- "$0")/lib/scratch.sh"

HERE=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
SCRIPTS="$HERE/../../hooks/scripts"
RUN="$SCRIPTS/knossos-run.sh"
failures=0
STUBS=$(mktemp -d)
# The wrapper hands the binary the project's physical path. Under a TMPDIR that
# is itself a symbolic link that differs from the spelling given, so every
# expectation below compares against the resolved path, never a literal.
mkdir -p "$STUBS/proj"
ABS_PROJ=$(CDPATH='' cd -- "$STUBS/proj" && pwd -P)

expect_silent_success() {
    label=$1; shift
    out=$("$@" 2>/dev/null); status=$?
    if [ "$status" -ne 0 ] || [ -n "$out" ]; then
        printf 'FAIL %s (status %s, output %s)\n' "$label" "$status" "$out"; failures=$((failures + 1))
    else
        printf 'ok   %s\n' "$label"
    fi
}

expect_output() {
    label=$1; expected=$2; shift 2
    out=$("$@" 2>/dev/null); status=$?
    if [ "$status" -ne 0 ] || [ "$out" != "$expected" ]; then
        printf 'FAIL %s (status %s, output %s)\n' "$label" "$status" "$out"; failures=$((failures + 1))
    else
        printf 'ok   %s\n' "$label"
    fi
}

# A call the wrapper does not let through: one refusal line naming the wrapper,
# and nothing else. Every refused case runs a stub that would print its argv,
# so a call that slipped through shows as that argv instead.
expect_refused() {
    label=$1; shift
    out=$("$@" 2>/dev/null); status=$?
    case "$out" in
        '{"status":"refused","by":"wrapper","reason":"'*'"}') refused=yes ;;
        *) refused=no ;;
    esac
    if [ "$status" -ne 0 ] || [ "$refused" != yes ]; then
        printf 'FAIL %s (status %s, output %s)\n' "$label" "$status" "$out"; failures=$((failures + 1))
    else
        printf 'ok   %s\n' "$label"
    fi
}

printf '#!/bin/sh\nexit 3\n' > "$STUBS/failing"; chmod +x "$STUBS/failing"
printf '#!/bin/sh\nprintf "%%s|" "$@"\n' > "$STUBS/echoing"; chmod +x "$STUBS/echoing"
# shellcheck disable=SC2016
printf '#!/bin/sh\nprintf "%%s|%%s" "${KNOSSOS_DATA_DIR:-}" "${KNOSSOS_ROOTS_FILE:-}"\n' > "$STUBS/envdump"; chmod +x "$STUBS/envdump"

NO_BINARY='{"status":"no-binary"}'
# A PATH with the one outside tool the wrappers need and nothing else: no
# knossos, no docker. An empty PATH would fail on dirname first and prove nothing.
mkdir -p "$STUBS/bare"
ln -s "$(command -v dirname)" "$STUBS/bare/dirname"
# The one failure the wrapper reports: the mod turns itself off on it.
expect_output 'missing binary says so' "$NO_BINARY" env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" dashboard "$STUBS/proj"
expect_output 'missing binary says so for a turn brief' "$NO_BINARY" env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" turn-brief "$STUBS/proj"
expect_silent_success 'failing binary' env KNOSSOS_BIN="$STUBS/failing" /bin/sh "$RUN" dashboard /tmp
# A binary that outlives the bound is cut off: it would print once it woke, so
# an unbounded run shows as its output, and as the time it took.
printf '#!/bin/sh\nsleep 5\nprintf late\n' > "$STUBS/sleeper"; chmod +x "$STUBS/sleeper"
started=$(date +%s)
out=$(env KNOSSOS_BIN="$STUBS/sleeper" KNOSSOS_RUN_TIMEOUT=1 /bin/sh "$RUN" dashboard /tmp 2>/dev/null); status=$?
elapsed=$(($(date +%s) - started))
if [ "$status" -ne 0 ] || [ -n "$out" ] || [ "$elapsed" -ge 3 ]; then
    printf 'FAIL %s (status %s, output %s, %s s)\n' 'a binary past the bound is cut off at it' "$status" "$out" "$elapsed"; failures=$((failures + 1))
else
    printf 'ok   %s\n' 'a binary past the bound is cut off at it'
fi
# A bound the wrapper cannot use is refused, never handed to timeout: 0 is no
# bound at all, and a word fails every run.
for bad in 0 00 1s abc -1 86401 99999999999999999999; do
    expect_refused "KNOSSOS_RUN_TIMEOUT='$bad' is refused" env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_RUN_TIMEOUT="$bad" /bin/sh "$RUN" dashboard "$STUBS/proj"
done
expect_output 'a bound with leading zeros is the number it spells' "dashboard|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_RUN_TIMEOUT=0086400 /bin/sh "$RUN" dashboard "$STUBS/proj"
out=$(env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_RUN_TIMEOUT=99999999999999999999 /bin/sh "$RUN" dashboard "$STUBS/proj" 2>/dev/null)
case "$out" in
    *'more than a day'*) printf 'ok   %s\n' 'an overflowing bound is refused as more than a day' ;;
    *) printf 'FAIL %s (output %s)\n' 'an overflowing bound is refused as more than a day' "$out"; failures=$((failures + 1)) ;;
esac
expect_output 'watch takes no bound, whatever KNOSSOS_RUN_TIMEOUT says' "watch|$ABS_PROJ|--shared|" \
    env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_RUN_TIMEOUT=0 /bin/sh "$RUN" watch "$STUBS/proj"
expect_refused 'unknown subcommand' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" bogus /tmp
# scan is the pane's rescan: it runs `knossos rescan`, never `knossos scan`, and takes nothing but the project.
expect_output 'scan runs the rescan command on the project' "rescan|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" scan "$STUBS/proj"
expect_refused 'scan refuses an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" scan "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'scan refuses a second argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" scan "$STUBS/proj" extra
expect_output 'missing binary says so for a scan' "$NO_BINARY" env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" scan "$STUBS/proj"
# A scan that dies without an answer is the one failure besides a kill or the bound that is said: the pane
# would otherwise read silence as "knossos said nothing". Exit 0 all the same, and any other subcommand stays silent.
expect_output 'failing binary on a scan says it crashed' '{"status":"crashed","exit":3}' env KNOSSOS_BIN="$STUBS/failing" /bin/sh "$RUN" scan /tmp
# allow-root: the root alone, always with --execute, and only into a roots file the installation (or the environment) names.
expect_output 'allow-root grants the root with --execute' "allow-root|$ABS_PROJ|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_ROOTS_FILE=/tmp/roots.json /bin/sh "$RUN" allow-root "$STUBS/proj"
expect_refused 'allow-root without a named roots file says why' \
    env -u KNOSSOS_ROOTS_FILE KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" allow-root "$STUBS/proj"
expect_refused 'allow-root refuses an option' \
    env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_ROOTS_FILE=/tmp/roots.json /bin/sh "$RUN" allow-root "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'allow-root refuses a second argument' \
    env KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_ROOTS_FILE=/tmp/roots.json /bin/sh "$RUN" allow-root "$STUBS/proj" extra
expect_silent_success 'failing binary on allow-root' \
    env KNOSSOS_BIN="$STUBS/failing" KNOSSOS_ROOTS_FILE=/tmp/roots.json /bin/sh "$RUN" allow-root /tmp
expect_refused 'missing project dir' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard
expect_silent_success 'unenterable project dir' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard /nonexistent/dir
expect_output 'passes arguments with spaces intact' "turn-brief|$ABS_PROJ|--files=a, b.php|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" '--files=a, b.php'

# dashboard and turn-brief take only the options the mod builds: `--db=...`
# would point the run at another graph, `--policies=...` would read a file.
expect_output 'dashboard passes its threshold and axes' "dashboard|$ABS_PROJ|--fan-in-threshold=20|--boundaries=100|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard "$STUBS/proj" --fan-in-threshold=20 --boundaries=100
expect_refused 'dashboard refuses --db' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'dashboard refuses --db after its own options' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard "$STUBS/proj" --fan-in-threshold=20 --db=/tmp/other.sqlite
expect_refused 'dashboard refuses a threshold that is no number' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard "$STUBS/proj" --fan-in-threshold=2x
expect_refused 'dashboard refuses its options out of order' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" dashboard "$STUBS/proj" --boundaries=100 --fan-in-threshold=20
expect_output 'turn-brief passes every option the mod builds' "turn-brief|$ABS_PROJ|--files=src/a.php|--files=/abs/b.php|--since=scan_1|--reuse-scan|--no-policies|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" --files=src/a.php --files=/abs/b.php --since=scan_1 --reuse-scan --no-policies
expect_refused 'turn-brief refuses --db' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'turn-brief refuses --db after its files' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" --files=src/a.php --db=/tmp/other.sqlite
expect_refused 'turn-brief refuses --policies' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" --policies=/tmp/p.json
expect_refused 'turn-brief refuses a file after a flag' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" --no-policies --files=src/a.php
expect_refused 'turn-brief refuses a snapshot that is no plain id' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" turn-brief "$STUBS/proj" '--since=a b'

# A relative project directory is resolved after the cd, so the binary and the
# bind mount receive the absolute path rather than one that means nothing from
# inside the directory.
expect_output 'relative project directory reaches the binary as an absolute path' "dashboard|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh -c "cd '$STUBS' && /bin/sh '$RUN' dashboard proj"

# Install-time data location: lib.sh carries a placeholder the installer fills.
# The wrapper sources lib.sh from its own directory, so each case runs a copy.
install_copy() {
    dir=$1; data=$2
    mkdir -p "$dir"
    cp "$RUN" "$SCRIPTS/guard.sh" "$SCRIPTS/run-args.sh" "$dir/"
    if [ -n "$data" ]; then
        sed "s|__KNOSSOS_DATA_DIR__|$data|" "$SCRIPTS/lib.sh" > "$dir/lib.sh"
    else
        cp "$SCRIPTS/lib.sh" "$dir/lib.sh"
    fi
}

install_copy "$STUBS/plain" ''
expect_output 'uninstalled placeholder leaves the data location unset' '|' \
    env -u KNOSSOS_DATA_DIR -u KNOSSOS_ROOTS_FILE KNOSSOS_BIN="$STUBS/envdump" /bin/sh "$STUBS/plain/knossos-run.sh" dashboard /tmp

install_copy "$STUBS/baked" '/x y/data'
expect_output 'installed data location reaches the binary' '/x y/data|/x y/data/roots.json' \
    env -u KNOSSOS_DATA_DIR -u KNOSSOS_ROOTS_FILE KNOSSOS_BIN="$STUBS/envdump" /bin/sh "$STUBS/baked/knossos-run.sh" dashboard /tmp

expect_output 'environment data location wins over the installed one' '/env|/x y/data/roots.json' \
    env -u KNOSSOS_ROOTS_FILE KNOSSOS_DATA_DIR=/env KNOSSOS_BIN="$STUBS/envdump" /bin/sh "$STUBS/baked/knossos-run.sh" dashboard /tmp

# A container install names the allow-list its host keeps, in the install directory.
install_copy "$STUBS/container-baked" '/x y/data'
sed "s|__KNOSSOS_ROOTS_FILE__|/x y/share/knossos/roots.json|" "$STUBS/container-baked/lib.sh" > "$STUBS/container-baked/lib.sh.new"
mv "$STUBS/container-baked/lib.sh.new" "$STUBS/container-baked/lib.sh"
expect_output "a container install's roots file reaches the binary" '/x y/data|/x y/share/knossos/roots.json' \
    env -u KNOSSOS_DATA_DIR -u KNOSSOS_ROOTS_FILE KNOSSOS_BIN="$STUBS/envdump" /bin/sh "$STUBS/container-baked/knossos-run.sh" dashboard /tmp

# A wrapper installed without its library must still be silent.
mkdir -p "$STUBS/nolib"
cp "$RUN" "$SCRIPTS/guard.sh" "$SCRIPTS/run-args.sh" "$STUBS/nolib/"
expect_silent_success 'missing lib.sh' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$STUBS/nolib/knossos-run.sh" dashboard /tmp
# So must one without the guard or the argument checks it sources: nothing runs unchecked.
for sourced in guard.sh run-args.sh; do
    mkdir -p "$STUBS/no-$sourced"
    cp "$RUN" "$SCRIPTS/guard.sh" "$SCRIPTS/run-args.sh" "$SCRIPTS/lib.sh" "$STUBS/no-$sourced/"
    rm "$STUBS/no-$sourced/$sourced"
    expect_silent_success "missing $sourced" env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$STUBS/no-$sourced/knossos-run.sh" dashboard /tmp
done

# component-detail: one component name after the project directory, passed
# through intact; anything that could read as an option is refused.
printf '#!/bin/sh\nprintf "%%s\\n" "{\\"status\\":\\"not-found\\"}"\n' > "$STUBS/unmatched"; chmod +x "$STUBS/unmatched"

expect_output 'component-detail passes the name intact' "component-detail|$ABS_PROJ|App\\My Router|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" component-detail "$STUBS/proj" 'App\My Router'
expect_output 'component-detail passes an unmatched component through' '{"status":"not-found"}' \
    env KNOSSOS_BIN="$STUBS/unmatched" /bin/sh "$RUN" component-detail /tmp Nope
expect_output 'component-detail with a missing binary says so' "$NO_BINARY" \
    env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" component-detail "$STUBS/proj" Router
expect_refused 'component-detail without a name' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" component-detail /tmp
expect_refused 'component-detail with two names' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" component-detail /tmp A B
expect_refused 'component-detail with a name that reads as an option' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" component-detail /tmp --db=/elsewhere
expect_refused 'the old inspect subcommand is gone' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" inspect /tmp p1 Router

# file-detail: one file relative to the project directory, handed to the
# binary as the file's own path; an option, an absolute path or nothing at all
# is refused.
expect_output 'file-detail passes the file under the project, spaces intact' "file-detail|$ABS_PROJ/src/My File.php|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail "$STUBS/proj" 'src/My File.php'
expect_output 'file-detail with a missing binary says so' "$NO_BINARY" \
    env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" file-detail "$STUBS/proj" a.php
expect_refused 'file-detail without a file' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail /tmp
expect_refused 'file-detail with two files' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail /tmp a.php b.php
expect_refused 'file-detail with a file that reads as an option' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail /tmp --db=/elsewhere
expect_refused 'file-detail with an absolute path' \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail /tmp /etc/passwd

# file-context: one file relative to the project, as file-detail takes it.
expect_output 'file-context passes the file under the project' "file-context|$ABS_PROJ/src/My File.php|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-context "$STUBS/proj" 'src/My File.php'
expect_refused 'file-context with an absolute path' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-context /tmp /etc/passwd
for path in '..' '../x.php' 'src/../../etc/passwd' 'src/..'; do
    expect_refused "file-detail refuses $path" \
        env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-detail "$STUBS/proj" "$path"
    expect_refused "file-context refuses $path" \
        env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-context "$STUBS/proj" "$path"
done
expect_refused 'file-context with a file that reads as an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-context /tmp --db=/elsewhere
expect_refused 'file-context without a file' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" file-context /tmp
# A file under the project that is a link out of it (directly, through a
# linked directory or a chain of links) is refused: the binary would read the
# file it lands on. A link that stays inside is followed.
mkdir -p "$STUBS/outside" "$STUBS/proj/src"
printf 'secret\n' > "$STUBS/outside/secret.php"
ln -s "$STUBS/outside/secret.php" "$STUBS/proj/src/escape.php"
ln -s "$STUBS/outside" "$STUBS/proj/linked"
ln -s escape.php "$STUBS/proj/src/chain.php"
ln -s ../../outside/secret.php "$STUBS/proj/src/relative.php"
printf 'ok\n' > "$STUBS/proj/src/real.php"
ln -s real.php "$STUBS/proj/src/inside.php"
for sub in file-detail file-context; do
    for path in src/escape.php linked/secret.php src/chain.php src/relative.php; do
        expect_refused "$sub refuses $path, a link out of the project" env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" "$sub" "$STUBS/proj" "$path"
    done
    expect_output "$sub follows a link that stays inside" "$sub|$ABS_PROJ/src/inside.php|--json|" \
        env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" "$sub" "$STUBS/proj" src/inside.php
    expect_output "$sub reads a file that is not there yet" "$sub|$ABS_PROJ/src/gone.php|--json|" \
        env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" "$sub" "$STUBS/proj" src/gone.php
done

# graph-search: what was typed into the finder, one printable line and nothing else.
expect_output 'graph-search passes what was typed' "graph-search|$ABS_PROJ|--query=dash svc|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" '--query=dash svc'
expect_refused 'graph-search refuses an empty query' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" --query=
expect_refused 'graph-search refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'graph-search refuses a second argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" --query=a --db=/tmp/x
expect_refused 'graph-search refuses a query with a line break' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" "--query=a
b"
expect_refused 'graph-search refuses a query past 200 characters' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" "--query=$(printf '%0201d' 0)"
# branch-diff: the branch against its merge base, with nothing but the project.
expect_output 'branch-diff asks for the project alone' "branch-diff|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" branch-diff "$STUBS/proj"
expect_refused 'branch-diff refuses an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" branch-diff "$STUBS/proj" --db=/tmp/other.sqlite
# Non-ASCII text is text in any locale, and counted by its characters, not its bytes.
E200=$(i=0; while [ "$i" -lt 200 ]; do printf '\303\251'; i=$((i + 1)); done)
expect_output 'graph-search passes a non-ASCII query under the C locale' "graph-search|$ABS_PROJ|--query=écran|--json|" \
    env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" '--query=écran'
expect_output 'graph-search passes 200 non-ASCII characters' "graph-search|$ABS_PROJ|--query=$E200|--json|" \
    env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" "--query=$E200"
expect_refused 'graph-search refuses 201 non-ASCII characters' env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" "--query=${E200}é"
expect_refused 'graph-search refuses a tab' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" graph-search "$STUBS/proj" "--query=a$(printf '\t')b"
expect_output 'blast-radius passes a non-ASCII component' "blast-radius|$ABS_PROJ|--component=App\\Écran|--json|" \
    env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" blast-radius "$STUBS/proj" '--component=App\Écran'
expect_output 'path-between passes non-ASCII ends' "path-between|$ABS_PROJ|--from=Ä|--to=Ö|--json|" \
    env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" path-between "$STUBS/proj" --from=Ä --to=Ö
expect_output 'annotate previews a non-ASCII note' "annotate|$ABS_PROJ|--component=A|--value=geprüft|--json|" \
    env LC_ALL=C KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --value=geprüft
# churn, blast-radius, path-between: the project and the components asked for, and nothing else.
expect_output 'churn asks for the project alone' "churn|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" churn "$STUBS/proj"
expect_refused 'churn refuses an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" churn "$STUBS/proj" --db=/tmp/other.sqlite
expect_output 'blast-radius passes the component' "blast-radius|$ABS_PROJ|--component=App\\Greeter::greet|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" blast-radius "$STUBS/proj" '--component=App\Greeter::greet'
expect_refused 'blast-radius refuses an empty component' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" blast-radius "$STUBS/proj" --component=
expect_refused 'blast-radius refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" blast-radius "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'blast-radius refuses a second argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" blast-radius "$STUBS/proj" --component=A --db=/tmp/x
expect_output 'path-between passes both ends in order' "path-between|$ABS_PROJ|--from=A|--to=B|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" path-between "$STUBS/proj" --from=A --to=B
expect_refused 'path-between refuses the ends swapped' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" path-between "$STUBS/proj" --to=B --from=A
expect_refused 'path-between refuses one end' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" path-between "$STUBS/proj" --from=A
expect_refused 'path-between refuses an end with a line break' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" path-between "$STUBS/proj" --from=A "--to=B
C"
# annotate: a preview unless --execute comes last; the note one printable line of at most 2,000 characters.
expect_output 'annotate previews a note' "annotate|$ABS_PROJ|--component=A|--value=a note|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A '--value=a note'
expect_output 'annotate records a confirmed note' "annotate|$ABS_PROJ|--component=A|--value=a note|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A '--value=a note' --execute
expect_refused 'annotate refuses another third argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --value=x --db=/tmp/x
expect_refused 'annotate refuses the value first' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --value=x --component=A
expect_refused 'annotate refuses a note with a line break' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A "--value=a
b"
expect_refused 'annotate refuses a note past 2,000 characters' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A "--value=$(printf '%02001d' 0)"
# A note, a reason or an edited note is never empty where one is given.
expect_refused 'annotate refuses an empty note' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --value=
expect_refused 'annotate refuses an empty note it would record' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --value= --execute
expect_refused 'note-adopt refuses an empty note' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-adopt "$STUBS/proj" --component=A --value= --execute
expect_refused 'note-check refuses an empty reason' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --value= --execute
expect_output 'note-check flags without a reason' "note-check|$ABS_PROJ|--component=A|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --execute
# annotate removes a note: the component, --remove, then the author and the kind it names, and --execute last.
expect_output 'annotate removes the model note it names' "annotate|$ABS_PROJ|--component=A|--remove|--author=model|--kind=note|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --remove --author=model --kind=note --execute
expect_output 'annotate previews removing the persons note' "annotate|$ABS_PROJ|--component=A|--remove|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --remove
expect_refused 'annotate refuses an author it does not know' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --remove --author=root
expect_refused 'annotate refuses the check kind' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --remove --kind=check
expect_refused 'annotate refuses a remove with a note' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" annotate "$STUBS/proj" --component=A --remove --value=x
# notes: the filter from its fixed set, then the text, each at most once.
expect_output 'notes asks for the project alone' "notes|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes "$STUBS/proj"
expect_output 'notes passes a filter and a text' "notes|$ABS_PROJ|--filter=stale|--text=cache|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes "$STUBS/proj" --filter=stale --text=cache
expect_refused 'notes refuses a filter it does not know' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes "$STUBS/proj" --filter=everything
expect_refused 'notes refuses the text first' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes "$STUBS/proj" --text=a --filter=all
expect_refused 'notes refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes "$STUBS/proj" --db=/tmp/x
# note-adopt: the component, the edited note, --execute last.
expect_output 'note-adopt records the edited note' "note-adopt|$ABS_PROJ|--component=A|--value=mine|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-adopt "$STUBS/proj" --component=A --value=mine --execute
expect_refused 'note-adopt refuses an option-looking component' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-adopt "$STUBS/proj" --db=/tmp/x
expect_refused 'note-adopt refuses a note with a line break' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-adopt "$STUBS/proj" --component=A "--value=a
b"
# note-move: the component, where it goes, the author and the kind, --execute last.
expect_output 'note-move moves a model note' "note-move|$ABS_PROJ|--component=A|--to=B|--author=model|--kind=note|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-move "$STUBS/proj" --component=A --to=B --author=model --kind=note --execute
expect_refused 'note-move refuses no target' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-move "$STUBS/proj" --component=A
expect_refused 'note-move refuses an empty target' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-move "$STUBS/proj" --component=A --to=
expect_refused 'note-move refuses --execute before the author' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-move "$STUBS/proj" --component=A --to=B --execute --author=model
# note-check: the component, the reason or --remove, --execute last.
expect_output 'note-check flags with a reason' "note-check|$ABS_PROJ|--component=A|--value=still?|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --value=still? --execute
expect_output 'note-check takes the flag back' "note-check|$ABS_PROJ|--component=A|--remove|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --remove --execute
expect_refused 'note-check refuses a reason and a remove' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --value=x --remove
expect_refused 'note-check refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-check "$STUBS/proj" --component=A --db=/tmp/x
# note-confirm: the component, --execute last, nothing else.
expect_output 'note-confirm confirms a note' "note-confirm|$ABS_PROJ|--component=A|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-confirm "$STUBS/proj" --component=A --execute
expect_refused 'note-confirm refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-confirm "$STUBS/proj" --component=A --value=x
expect_refused 'note-confirm refuses no component' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" note-confirm "$STUBS/proj" --execute
# notes-export: nothing but the project; the file is always the project's own.
expect_output 'notes-export exports the notes' "notes-export|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-export "$STUBS/proj"
expect_refused 'notes-export refuses a file' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-export "$STUBS/proj" --file=/tmp/x.json
# notes-import: a preview takes nothing; the write takes --execute and the previewed hash.
expect_output 'notes-import previews' "notes-import|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-import "$STUBS/proj"
expect_output 'notes-import imports what was previewed' "notes-import|$ABS_PROJ|--execute|--expect=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-import "$STUBS/proj" --execute --expect=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
expect_refused 'notes-import refuses a file' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-import "$STUBS/proj" --file=/tmp/x.json
expect_refused 'notes-import refuses a hash that is not one' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-import "$STUBS/proj" --execute --expect=xyz
expect_refused 'notes-import refuses the hash before --execute' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" notes-import "$STUBS/proj" --expect=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa --execute

# config: the settings with nothing, or one change with the hash of the file it was decided on.
expect_output 'config lists the settings' "config|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj"
expect_output 'config previews a change' "config|$ABS_PROJ|--set=ignores.+|--value=a b|--expect=none|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --set=ignores.+ '--value=a b' --expect=none
expect_output 'config writes a change' "config|$ABS_PROJ|--unset=limits.max_files|--expect=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa|--execute|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --unset=limits.max_files --expect=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa --execute
expect_refused 'config refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --db=/tmp/x.sqlite
expect_refused 'config refuses a change without the hash' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --unset=limits.max_files --execute
expect_refused 'config refuses a hash that is not one' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --unset=limits.max_files --expect=xyz
expect_refused 'config refuses a key without its value' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --set=limits.max_files --expect=none
expect_refused 'config refuses an option after the change' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" --set=limits.max_files --value=1 --expect=none --db=/tmp/x.sqlite
expect_refused 'config refuses a key that is no name' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" config "$STUBS/proj" '--unset=a b' --expect=none

# watch: the live watcher, `knossos watch --shared`, with at most its poll interval.
expect_output 'watch runs the shared watcher on the project' "watch|$ABS_PROJ|--shared|--poll-ms=1500|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj" --poll-ms=1500
expect_output 'watch without a poll interval leaves it to the binary' "watch|$ABS_PROJ|--shared|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj"
expect_refused 'watch refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'watch refuses a poll interval that is not a number' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj" --poll-ms=1e3
expect_refused 'watch refuses an empty poll interval' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj" --poll-ms=
expect_refused 'watch refuses a second argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" watch "$STUBS/proj" --poll-ms=1 extra
expect_output 'missing binary says so for a watch' "$NO_BINARY" env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" watch "$STUBS/proj"
# session-changes: what changed since the session began, read from the scan ledger, with nothing but that snapshot.
expect_output 'session-changes reads since the snapshot it names' "session-changes|$ABS_PROJ|--since=scan_ab12|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --since=scan_ab12
expect_output 'session-changes reads the working tree when asked' "session-changes|$ABS_PROJ|--working-tree|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --working-tree
expect_refused 'session-changes refuses the working tree with a snapshot' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --working-tree --since=s1
expect_refused 'session-changes refuses the working tree with a value' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --working-tree=1
expect_refused 'session-changes refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'session-changes refuses a snapshot that is not a plain id' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" '--since=a b'
expect_refused 'session-changes refuses no snapshot' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj"
expect_refused 'session-changes refuses a second argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-changes "$STUBS/proj" --since=s1 --db=/tmp/x
# session-verdict: what the session made worse and better, by the snapshot and the commit it began at.
expect_output 'session-verdict passes the snapshot and the commit' "session-verdict|$ABS_PROJ|--since=scan_ab12|--rev=abcdef1|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --since=scan_ab12 --rev=abcdef1
expect_output 'session-verdict takes the snapshot alone' "session-verdict|$ABS_PROJ|--since=scan_ab12|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --since=scan_ab12
expect_refused 'session-verdict refuses no snapshot' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj"
expect_refused 'session-verdict refuses the commit first' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --rev=abcdef1 --since=s1
expect_refused 'session-verdict refuses a commit that is no hex id' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --since=s1 --rev=HEAD~1xx
expect_refused 'session-verdict refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --since=s1 --db=/tmp/other.sqlite
expect_refused 'session-verdict refuses a third argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-verdict "$STUBS/proj" --since=s1 --rev=abcdef1 --json
# boundary-couplings: one heat map cell spelled out, by its two boundaries, in that order and nothing else.
expect_output 'boundary-couplings passes the two boundaries' "boundary-couplings|$ABS_PROJ|--from=namespace:App\\Core|--to=module:hooks (+ts)|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" '--from=namespace:App\Core' '--to=module:hooks (+ts)'
expect_refused 'boundary-couplings refuses another option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" --from=a --db=/tmp/other.sqlite
expect_refused 'boundary-couplings refuses the boundaries swapped' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" --to=a --from=b
expect_refused 'boundary-couplings refuses an empty boundary' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" --from= --to=b
expect_refused 'boundary-couplings refuses a boundary with a line break' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" --from=a "--to=b
c"
expect_refused 'boundary-couplings refuses a third argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" boundary-couplings "$STUBS/proj" --from=a --to=b --json
# session-head: the commit the session starts at, with nothing but the project.
expect_output 'session-head asks for the project alone' "session-head|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-head "$STUBS/proj"
expect_refused 'session-head refuses an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-head "$STUBS/proj" --db=/tmp/other.sqlite
# active-scan: which snapshot the graph is at, asked while no watcher runs, with nothing but the project.
expect_output 'active-scan asks for the project alone' "active-scan|$ABS_PROJ|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" active-scan "$STUBS/proj"
expect_refused 'active-scan refuses an option' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" active-scan "$STUBS/proj" --db=/tmp/other.sqlite
# session-diff: one file's change since that commit, a hex id and a file inside the project, in that order.
REV=0123456789abcdef0123456789abcdef01234567
expect_output 'session-diff passes the commit and the file' "session-diff|$ABS_PROJ|--rev=$REV|--file=src/a b.php|--json|" \
    env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-diff "$STUBS/proj" "--rev=$REV" '--file=src/a b.php'
for bad in '--rev=HEAD' '--rev=' '--rev=abc' "--rev=$REV$REV$REV" '--since=s1'; do
    expect_refused "session-diff refuses $bad" env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-diff "$STUBS/proj" "$bad" --file=src/a.php
done
for bad in '--file=/etc/passwd' '--file=../x' '--file=src/../../x' '--file=..' '--file=src/..' '--file=--output=x' '--file=' '--db=/tmp/x'; do
    expect_refused "session-diff refuses $bad" env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-diff "$STUBS/proj" "--rev=$REV" "$bad"
done
expect_refused 'session-diff refuses a third argument' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-diff "$STUBS/proj" "--rev=$REV" --file=a.php extra
expect_refused 'session-diff refuses the file before the commit' env KNOSSOS_BIN="$STUBS/echoing" /bin/sh "$RUN" session-diff "$STUBS/proj" --file=a.php "--rev=$REV"
expect_output 'missing binary says so for a session diff' "$NO_BINARY" env KNOSSOS_BIN=/nonexistent/knossos PATH="$STUBS/bare" HOME=/nonexistent /bin/sh "$RUN" session-diff "$STUBS/proj" "--rev=$REV" --file=a.php
# The real binary against a real repository: the head it names is the one git has, and a file's diff comes back.
if command -v git >/dev/null 2>&1 && command -v php >/dev/null 2>&1; then
    REPO="$STUBS/repo"
    git init --quiet "$REPO" && printf 'one\n' > "$REPO/a.txt" \
        && git -C "$REPO" add a.txt && git -C "$REPO" -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false commit --quiet -m one
    HEAD_REV=$(git -C "$REPO" rev-parse HEAD)
    HEAD_BRANCH=$(git -C "$REPO" symbolic-ref --short HEAD)
    REAL_REPO=$(CDPATH='' cd -- "$REPO" && pwd -P)
    expect_output 'session-head names the commit and the branch the project is at' "{\"status\":\"ok\",\"path\":\"$REAL_REPO\",\"rev\":\"$HEAD_REV\",\"branch\":\"$HEAD_BRANCH\"}" \
        env KNOSSOS_BIN="$HERE/../../bin/knossos" /bin/sh "$RUN" session-head "$REPO"
    expect_output 'active-scan says a repository no graph scanned is none' '{"status":"none"}' \
        env KNOSSOS_BIN="$HERE/../../bin/knossos" /bin/sh "$RUN" active-scan "$REPO"
    printf 'two\n' >> "$REPO/a.txt"
    out=$(env KNOSSOS_BIN="$HERE/../../bin/knossos" /bin/sh "$RUN" session-diff "$REPO" "--rev=$HEAD_REV" --file=a.txt)
    case "$out" in
        *'"kind":"changed"'*'@@ -1 +1,2 @@\n one\n+two\n'*) printf 'ok   %s\n' 'session-diff answers with the hunks since the commit' ;;
        *) printf 'FAIL %s (output %s)\n' 'session-diff answers with the hunks since the commit' "$out"; failures=$((failures + 1)) ;;
    esac
fi
# The watcher replaces the wrapper's shell: stopping the process the session started stops the watcher.
printf '#!/bin/sh\nprintf "%%s" "$$"\n' > "$STUBS/pid"; chmod +x "$STUBS/pid"
env KNOSSOS_BIN="$STUBS/pid" /bin/sh "$RUN" watch "$STUBS/proj" > "$STUBS/pid.out" &
started=$!
wait "$started"
if [ "$(cat "$STUBS/pid.out")" = "$started" ]; then
    printf 'ok   %s\n' 'watch execs the binary in place of the wrapper'
else
    printf 'FAIL %s (wrapper %s, binary %s)\n' 'watch execs the binary in place of the wrapper' "$started" "$(cat "$STUBS/pid.out")"; failures=$((failures + 1))
fi

# The container variant, emitted with its placeholders filled, against a docker stand-in.
mkdir -p "$STUBS/container" "$STUBS/dockerbin"
sed -e "s|__KNOSSOS_IMAGE__|img:1|" -e "s|__KNOSSOS_DATA__|/srv/data|" "$SCRIPTS/knossos-run-container.sh" > "$STUBS/container/knossos-run.sh"
cp "$SCRIPTS/guard.sh" "$SCRIPTS/run-args.sh" "$STUBS/container/"
# Drops `run --rm` and the `-v` mounts, writes each `-e` to `env` beside it, says `user=<uid:gid>` when the run names a user, then prints the image and its argv.
# `--init` and `--name` are recorded in `flags` beside it, and `rm -f <name>` in `removed`.
cat > "$STUBS/dockerbin/docker" <<'STUB'
#!/bin/sh
if [ "$1" = rm ]; then printf '%s\n' "$*" >> "${0%/*}/removed"; exit 0; fi
shift 2
while [ "$#" -gt 0 ]; do
    case "$1" in
        -v) shift 2 ;;
        -e) printf '%s\n' "$2" >> "${0%/*}/env"; shift 2 ;;
        --user=*) printf 'user=%s|' "${1#--user=}"; shift ;;
        --init) printf 'init|' >> "${0%/*}/flags"; shift ;;
        -i) printf 'interactive|' >> "${0%/*}/flags"; shift ;;
        --name) printf 'name=%s|' "$2" >> "${0%/*}/flags"; shift 2 ;;
        *) break ;;
    esac
done
printf "%s|" "$@"
STUB
chmod +x "$STUBS/dockerbin/docker"
expect_output 'container component-detail passes the name intact' "img:1|component-detail|$ABS_PROJ|My Router|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" component-detail "$STUBS/proj" 'My Router'
expect_output 'container graph-search passes a non-ASCII query under the C locale' "img:1|graph-search|$ABS_PROJ|--query=écran|--json|" \
    env LC_ALL=C PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" graph-search "$STUBS/proj" '--query=écran'
expect_refused 'container graph-search refuses 201 non-ASCII characters' \
    env LC_ALL=C PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" graph-search "$STUBS/proj" "--query=${E200}é"
rm -f "$STUBS/dockerbin/env"
env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" churn "$STUBS/proj" >/dev/null
if [ "$(cat "$STUBS/dockerbin/env" 2>/dev/null)" = "KNOSSOS_GIT_SAFE_DIRECTORY=$ABS_PROJ" ]; then
    printf 'ok   %s\n' 'container names the mounted project as git'"'"'s safe directory'
else
    printf 'FAIL %s (env %s)\n' 'container names the mounted project as git'"'"'s safe directory' "$(cat "$STUBS/dockerbin/env" 2>/dev/null)"; failures=$((failures + 1))
fi
expect_output 'container dashboard keeps its arguments' "img:1|dashboard|$ABS_PROJ|--fan-in-threshold=20|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj" --fan-in-threshold=20
expect_output 'container with a relative project directory mounts and passes the absolute path' "img:1|dashboard|$ABS_PROJ|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh -c "cd '$STUBS' && /bin/sh '$STUBS/container/knossos-run.sh' dashboard proj"
expect_refused 'container component-detail with a name that reads as an option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" component-detail "$STUBS/proj" -x
expect_output 'container scan runs the rescan command' "img:1|rescan|$ABS_PROJ|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj"
# watch in a container: the same shared watcher, run attached (-i) so the
# watcher sees its stdin close with the docker client, told the client's id to
# report, since its own id names another process on the host.
: > "$STUBS/dockerbin/env"; : > "$STUBS/dockerbin/flags"
expect_output 'container watch runs the shared watcher on the project' "img:1|watch|$ABS_PROJ|--shared|--poll-ms=1500|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" watch "$STUBS/proj" --poll-ms=1500
if grep -qx 'KNOSSOS_WATCH_ALIVE=stdin' "$STUBS/dockerbin/env" && grep -qx 'KNOSSOS_WATCH_PID=[0-9][0-9]*' "$STUBS/dockerbin/env" && grep -qx 'KNOSSOS_WATCH_SESSION=[0-9][0-9]*' "$STUBS/dockerbin/env"; then
    printf 'ok   %s\n' 'container watch reports the client pid and watches its stdin'
else
    printf 'FAIL %s (env %s)\n' 'container watch reports the client pid and watches its stdin' "$(cat "$STUBS/dockerbin/env")"; failures=$((failures + 1))
fi
case "$(cat "$STUBS/dockerbin/flags")" in
    *interactive*init*name=knossos-hook-*|*init*interactive*name=knossos-hook-*) printf 'ok   %s\n' 'container watch runs attached, with --init and a name' ;;
    *) printf 'FAIL %s (flags %s)\n' 'container watch runs attached, with --init and a name' "$(cat "$STUBS/dockerbin/flags")"; failures=$((failures + 1)) ;;
esac
expect_refused 'container watch refuses another option' env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" watch "$STUBS/proj" --db=/tmp/other.sqlite
expect_refused 'container watch refuses a poll interval that is not a number' env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" watch "$STUBS/proj" --poll-ms=1e3
expect_refused 'container scan refuses an option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --db=/x
expect_output 'container allow-root grants the root with --execute' "img:1|allow-root|$ABS_PROJ|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" allow-root "$STUBS/proj"
expect_refused 'container allow-root refuses an option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" allow-root "$STUBS/proj" --db=/x
expect_output 'container file-detail passes the file under the project' "img:1|file-detail|$ABS_PROJ/src/A.php|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-detail "$STUBS/proj" src/A.php
expect_refused 'container file-detail with an absolute path' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-detail "$STUBS/proj" /etc/passwd
expect_refused 'container component-detail without a name' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" component-detail "$STUBS/proj"
expect_output 'container file-context passes the file under the project' "img:1|file-context|$ABS_PROJ/src/A.php|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-context "$STUBS/proj" src/A.php
# The same `..` guard as the local wrapper. The two cases above prove a valid
# path reaches docker through this harness, so silence here is the guard's.
for path in '..' '../x.php' 'src/../../etc/passwd' 'src/..'; do
    expect_refused "container file-detail refuses $path" \
        env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-detail "$STUBS/proj" "$path"
    expect_refused "container file-context refuses $path" \
        env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-context "$STUBS/proj" "$path"
done
expect_output 'container graph-search passes what was typed' "img:1|graph-search|$ABS_PROJ|--query=dash|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" graph-search "$STUBS/proj" --query=dash
expect_refused 'container graph-search refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" graph-search "$STUBS/proj" --db=/tmp/other.sqlite
expect_output 'container branch-diff asks for the project alone' "img:1|branch-diff|$ABS_PROJ|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" branch-diff "$STUBS/proj"
expect_output 'container churn asks for the project alone' "img:1|churn|$ABS_PROJ|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" churn "$STUBS/proj"
expect_output 'container annotate records a confirmed note' "img:1|annotate|$ABS_PROJ|--component=A|--value=n|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" annotate "$STUBS/proj" --component=A --value=n --execute
expect_refused 'container annotate refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" annotate "$STUBS/proj" --component=A --value=n --db=/tmp/x
expect_output 'container annotate removes a model note' "img:1|annotate|$ABS_PROJ|--component=A|--remove|--author=model|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" annotate "$STUBS/proj" --component=A --remove --author=model --execute
expect_output 'container notes passes the filter' "img:1|notes|$ABS_PROJ|--filter=missing|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" notes "$STUBS/proj" --filter=missing
expect_refused 'container notes refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" notes "$STUBS/proj" --db=/tmp/x
expect_output 'container note-adopt records the note' "img:1|note-adopt|$ABS_PROJ|--component=A|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" note-adopt "$STUBS/proj" --component=A --execute
expect_output 'container note-move moves the note' "img:1|note-move|$ABS_PROJ|--component=A|--to=B|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" note-move "$STUBS/proj" --component=A --to=B --execute
expect_refused 'container note-move refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" note-move "$STUBS/proj" --component=A --to=B --db=/tmp/x
expect_output 'container note-check flags the note' "img:1|note-check|$ABS_PROJ|--component=A|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" note-check "$STUBS/proj" --component=A --execute
expect_output 'container note-confirm confirms the note' "img:1|note-confirm|$ABS_PROJ|--component=A|--execute|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" note-confirm "$STUBS/proj" --component=A --execute
expect_output 'container path-between passes both ends' "img:1|path-between|$ABS_PROJ|--from=A|--to=B|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" path-between "$STUBS/proj" --from=A --to=B
expect_output 'container blast-radius passes the component' "img:1|blast-radius|$ABS_PROJ|--component=A|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" blast-radius "$STUBS/proj" --component=A
# The session commands, as the local wrapper takes them; the two that read git run as the caller, whom git trusts with the mounted project.
ME="$(id -u):$(id -g)"
expect_output 'container session-changes reads since the snapshot it names' "img:1|session-changes|$ABS_PROJ|--since=scan_ab12|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-changes "$STUBS/proj" --since=scan_ab12
expect_output 'container session-changes reads the working tree when asked' "img:1|session-changes|$ABS_PROJ|--working-tree|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-changes "$STUBS/proj" --working-tree
expect_refused 'container session-changes refuses the working tree with a snapshot' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-changes "$STUBS/proj" --working-tree --since=s1
expect_refused 'container session-changes refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-changes "$STUBS/proj" --db=/tmp/other.sqlite
expect_output 'container boundary-couplings passes the two boundaries' "img:1|boundary-couplings|$ABS_PROJ|--from=Edge|--to=Core|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" boundary-couplings "$STUBS/proj" --from=Edge --to=Core
expect_refused 'container boundary-couplings refuses another option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" boundary-couplings "$STUBS/proj" --from=Edge --db=/tmp/other.sqlite
expect_output 'container session-head runs as the caller' "user=$ME|img:1|session-head|$ABS_PROJ|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-head "$STUBS/proj"
expect_refused 'container session-head refuses an option' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-head "$STUBS/proj" --db=/tmp/other.sqlite
expect_output 'container session-diff runs as the caller with the commit and the file' "user=$ME|img:1|session-diff|$ABS_PROJ|--rev=$REV|--file=src/a b.php|--json|" \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-diff "$STUBS/proj" "--rev=$REV" '--file=src/a b.php'
for bad in --file=../a.php --file=/etc/passwd --file=-x --file=a/../../b; do
    expect_refused "container session-diff refuses $bad" env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-diff "$STUBS/proj" "--rev=$REV" "$bad"
done
expect_refused 'container session-diff refuses a commit that is not hex' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-diff "$STUBS/proj" --rev=HEAD~1xxxxxxxxx --file=a.php
expect_output 'container without docker says so' "$NO_BINARY" \
    env PATH="$STUBS/bare" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj"
printf '#!/bin/sh\nexit 1\n' > "$STUBS/dockerbin-failing"; mkdir -p "$STUBS/dockerfail"; mv "$STUBS/dockerbin-failing" "$STUBS/dockerfail/docker"; chmod +x "$STUBS/dockerfail/docker"
for path in src/escape.php linked/secret.php src/chain.php src/relative.php; do
    expect_refused "container file-detail refuses $path, a link out of the project" \
        env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" file-detail "$STUBS/proj" "$path"
done
expect_refused 'container refuses a bound of 0' \
    env KNOSSOS_RUN_TIMEOUT=0 PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj"
expect_refused 'container refuses an unknown subcommand' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" bogus "$STUBS/proj"
expect_refused 'container annotate refuses an empty note' \
    env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" annotate "$STUBS/proj" --component=A --value=
expect_silent_success 'container with a failing docker stays silent' \
    env PATH="$STUBS/dockerfail:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj"

# The dashboard's own bound is 30 s and the others' as before: a stand-in
# timeout tool prints the limit it was given instead of running anything.
mkdir -p "$STUBS/timeoutbin"
# shellcheck disable=SC2016 # $1 belongs to the stub, not to this script
printf '#!/bin/sh\nif [ "$1" = -k ]; then shift 2; fi\nprintf "%%s" "$1"\n' > "$STUBS/timeoutbin/timeout"; chmod +x "$STUBS/timeoutbin/timeout"
expect_output 'dashboard is bounded at 30 s' '30' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" dashboard "$STUBS/proj"
expect_output 'turn-brief is bounded at 60 s' '60' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" turn-brief "$STUBS/proj"
expect_output 'scan is bounded at 300 s' '300' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" scan "$STUBS/proj"
expect_output 'a first scan is bounded at 540 s' '540' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" scan "$STUBS/proj" --first
expect_output 'allow-root is bounded at 15 s' '15' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" KNOSSOS_ROOTS_FILE=/tmp/roots.json PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" allow-root "$STUBS/proj"
expect_output 'component-detail is bounded at 15 s' '15' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" component-detail "$STUBS/proj" X
expect_output 'file-detail is bounded at 15 s' '15' env -u KNOSSOS_RUN_TIMEOUT KNOSSOS_BIN="$STUBS/echoing" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" file-detail "$STUBS/proj" a.php
expect_output 'container session-diff is bounded at 15 s' '15' env -u KNOSSOS_RUN_TIMEOUT PATH="$STUBS/timeoutbin:$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" session-diff "$STUBS/proj" "--rev=$REV" --file=a.php
expect_output 'container dashboard is bounded at 30 s' '30' env -u KNOSSOS_RUN_TIMEOUT PATH="$STUBS/timeoutbin:$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj"
expect_output 'container first scan is bounded at 540 s' '540' env -u KNOSSOS_RUN_TIMEOUT PATH="$STUBS/timeoutbin:$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --first

# A timed-out container hook removes its container, not only the docker client.
# The stand-in timeout reports the run as timed out and records its kill delay;
# any other call it records as bounded and runs. The kill delay and the bounded
# removal together must fit inside the mod's own limit, which is the script's
# limit plus 5 s, or the mod kills the wrapper before the removal runs.
mkdir -p "$STUBS/timeoutkill"
cat > "$STUBS/timeoutkill/timeout" <<'STUB'
#!/bin/sh
if [ "$1" = -k ]; then printf 'kill-after=%s\n' "$2" >> "${0%/*}/calls"; exit 124; fi
printf 'bounded=%s %s\n' "$1" "$2" >> "${0%/*}/calls"
shift
exec "$@"
STUB
chmod +x "$STUBS/timeoutkill/timeout"
: > "$STUBS/dockerbin/removed"
env PATH="$STUBS/timeoutkill:$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj" >/dev/null 2>&1
if grep -q '^rm -f knossos-hook-' "$STUBS/dockerbin/removed"; then printf 'ok   timed-out container is removed\n'; else printf 'FAIL timed-out container is removed\n'; failures=$((failures + 1)); fi
if grep -qx 'kill-after=2' "$STUBS/timeoutkill/calls"; then printf 'ok   timed-out client is killed 2 s after the signal\n'; else printf 'FAIL timed-out client is killed 2 s after the signal (calls %s)\n' "$(cat "$STUBS/timeoutkill/calls" 2>/dev/null)"; failures=$((failures + 1)); fi
if grep -qx 'bounded=2 docker' "$STUBS/timeoutkill/calls"; then printf 'ok   container removal is bounded at 2 s\n'; else printf 'FAIL container removal is bounded at 2 s (calls %s)\n' "$(cat "$STUBS/timeoutkill/calls" 2>/dev/null)"; failures=$((failures + 1)); fi
# Every run carries an init process and a name the removal can address.
rm -f "$STUBS/dockerbin/flags"
env PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/proj" >/dev/null 2>&1
case "$(cat "$STUBS/dockerbin/flags" 2>/dev/null)" in
    init\|name=knossos-hook-*) printf 'ok   container run has --init and a name\n' ;;
    *) printf 'FAIL container run has --init and a name (flags %s)\n' "$(cat "$STUBS/dockerbin/flags" 2>/dev/null)"; failures=$((failures + 1)) ;;
esac

# The wrapper, like the SessionStart hook, never runs a project's own bin/knossos.
proj="$(mktemp -d)"
home="$(mktemp -d)"
mkdir -p "$proj/bin"
printf '#!/bin/sh\n: > "%s/RAN"\n' "$proj" > "$proj/bin/knossos"
chmod +x "$proj/bin/knossos"
env -u KNOSSOS_BIN PATH="$STUBS/bare" HOME="$home" /bin/sh "$RUN" dashboard "$proj" >/dev/null 2>&1
if [ -e "$proj/RAN" ]; then
    printf 'FAIL project-local binary was executed by the wrapper\n'
    failures=$((failures + 1))
else
    printf 'ok   wrapper never executes a project-local binary\n'
fi
rm -rf "$proj" "$home"

# A PATH entry that is not absolute resolves against the directory the
# wrapper has entered, which is the project: `node_modules/.bin`, `.` or an
# empty entry would find a program the repository ships. Each planted program
# leaves a marker if it runs. KNOSSOS_BIN is a trusted stub in the timeout
# cases and unset in the knossos ones; `tr` stays reachable through bare so
# the cases that reach it are not cut short.
#
# An absolute entry that points into the project (a tool manager adds
# `<project>/node_modules/.bin` that way) finds the same programs, whether it
# names the project directly or reaches it through a symbolic link.
ln -s "$(command -v tr)" "$STUBS/bare/tr" 2>/dev/null
ln -s "$STUBS/planted/node_modules/.bin" "$STUBS/linked-bin"
expect_no_planted_run() {
    label=$1; shift
    proj="$STUBS/planted"
    rm -rf "$proj"
    mkdir -p "$proj/node_modules/.bin"
    for tool in knossos timeout gtimeout docker tr dirname; do
        for dir in "$proj" "$proj/node_modules/.bin"; do
            printf '#!/bin/sh\n: > "%s/RAN"\n' "$proj" > "$dir/$tool"
            chmod +x "$dir/$tool"
        done
    done
    # The run must still reach its end and print (the trusted stub's argv, or
    # no-binary): one cut short before any lookup would leave no marker either.
    output=$("$@" 2>/dev/null)
    if [ -e "$proj/RAN" ]; then
        printf 'FAIL %s: a program the project ships was executed\n' "$label"; failures=$((failures + 1))
    elif [ -z "$output" ]; then
        printf 'FAIL %s: the run printed nothing, so it never got as far as the lookup\n' "$label"; failures=$((failures + 1))
    else
        printf 'ok   %s\n' "$label"
    fi
}
for entry in node_modules/.bin . '' "$STUBS/planted/node_modules/.bin" "$STUBS/linked-bin"; do
    expect_no_planted_run "PATH entry '$entry' never finds the project's knossos" \
        env -u KNOSSOS_BIN PATH="$entry:$STUBS/bare" HOME="$STUBS" /bin/sh "$RUN" dashboard "$STUBS/planted"
    expect_no_planted_run "PATH entry '$entry' never finds the project's timeout" \
        env KNOSSOS_BIN="$STUBS/echoing" PATH="$entry:$STUBS/bare" HOME="$STUBS" /bin/sh "$RUN" dashboard "$STUBS/planted"
    expect_no_planted_run "PATH entry '$entry' never finds the project's tr" \
        env KNOSSOS_BIN="$STUBS/echoing" PATH="$entry:$STUBS/bare" HOME="$STUBS" /bin/sh -c "cd '$STUBS/planted' && /bin/sh '$RUN' graph-search . --query=x"
    expect_no_planted_run "container: PATH entry '$entry' never finds the project's docker" \
        env PATH="$entry:$STUBS/bare" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/planted"
    expect_no_planted_run "container: PATH entry '$entry' never finds the project's timeout" \
        env PATH="$entry:$STUBS/dockerbin:$STUBS/bare" /bin/sh "$STUBS/container/knossos-run.sh" dashboard "$STUBS/planted"
done

# An entry that does not resolve is dropped rather than kept as written. The
# stub records the PATH it was started with: the dangling link must be gone
# while the resolving entry stays, so the filter ran and did not empty PATH.
mkdir -p "$STUBS/pathdump"
# shellcheck disable=SC2016
printf '#!/bin/sh\nprintf "%%s" "$PATH" > "%s/seen"\n' "$STUBS" > "$STUBS/pathdump/knossos"
chmod +x "$STUBS/pathdump/knossos"
ln -s "$STUBS/planted/future" "$STUBS/dangling"
rm -f "$STUBS/seen"
env KNOSSOS_BIN="$STUBS/pathdump/knossos" PATH="$STUBS/dangling:$STUBS/bare" HOME="$STUBS" /bin/sh "$RUN" dashboard "$STUBS/planted" >/dev/null 2>&1
seen="$(cat "$STUBS/seen" 2>/dev/null)"
if [ "$seen" = "$STUBS/bare" ]; then
    printf 'ok   a PATH entry that does not resolve is dropped\n'
else
    printf 'FAIL a PATH entry that does not resolve is dropped: PATH=%s\n' "$seen"; failures=$((failures + 1))
fi

[ "$failures" -eq 0 ] || exit 1
