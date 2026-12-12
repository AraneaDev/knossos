#!/bin/sh
# The wrappers' `scan --stream`: each progress line the binary writes on stderr
# reaches stdout as it is written, in order, and the last line is the envelope
# the non-stream scan prints; every path exits 0. For the local wrapper and the
# container one.
set -u
# shellcheck source=tests/shell/lib/scratch.sh
. "$(dirname -- "$0")/lib/scratch.sh"

HERE=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
SCRIPTS="$HERE/../../hooks/scripts"
RUN="$SCRIPTS/knossos-run.sh"
failures=0
STUBS=$(mktemp -d)
mkdir -p "$STUBS/proj" "$STUBS/bin" "$STUBS/timeoutbin"
ABS_PROJ=$(CDPATH='' cd -- "$STUBS/proj" && pwd -P)

pass() { printf 'ok   %s\n' "$1"; }
fail() {
    printf 'FAIL %s (%s)\n' "$1" "$2"
    failures=$((failures + 1))
}

D='{"event":"progress","stage":"discover","language":null,"done":3,"total":null,"elapsed_ms":5}'
P='{"event":"progress","stage":"parse","language":"python","done":1,"total":2,"elapsed_ms":10}'

# A binary that writes two progress lines and a PHP warning on stderr, then
# ends as STUB_MODE says: `ok` prints its argv as the result, `silent` prints
# nothing, `crash` exits 3, `kill` dies by SIGKILL, `sleep` outlasts a short
# bound, `wait` holds until the file `go` beside it exists, `hold` writes its
# pid and sleeps. A recorded failure goes to `recorded` beside it.
cat > "$STUBS/bin/knossos" <<'STUB'
#!/bin/sh
here=${0%/*}
if [ "$1" = record-scan-failure ]; then printf '%s\n' "$*" >> "$here/recorded"; exit 0; fi
printf '%s\n' '{"event":"progress","stage":"discover","language":null,"done":3,"total":null,"elapsed_ms":5}' >&2
printf 'PHP Warning:  something on stderr\n' >&2
case ${STUB_MODE:-ok} in
    wait) n=0; while [ ! -e "$here/go" ] && [ "$n" -lt 100 ]; do sleep 0.1; n=$((n + 1)); done ;;
    hold) printf '%s' "$$" > "$here/pid"; sleep 30 ;;
esac
printf '%s\n' '{"event":"progress","stage":"parse","language":"python","done":1,"total":2,"elapsed_ms":10}' >&2
case ${STUB_MODE:-ok} in
    silent) exit 0 ;;
    crash) exit 3 ;;
    kill) kill -9 "$$" ;;
    sleep) sleep 5 ;;
    hang) printf '%s' "$$" > "$here/pid"; exec sleep 300 ;;
    hangterm) printf '%s' "$$" > "$here/pid"; trap '' TERM; exec sleep 300 ;;
esac
printf '%s|' "$@"
printf '\n'
STUB
chmod +x "$STUBS/bin/knossos"

# A `timeout` that says it was used, then does what the real one does.
REAL_TIMEOUT=$(command -v timeout || command -v gtimeout)
printf '#!/bin/sh\nprintf used >> "%s/timeout-used"\nexec "%s" "$@"\n' "$STUBS" "$REAL_TIMEOUT" > "$STUBS/timeoutbin/timeout"
chmod +x "$STUBS/timeoutbin/timeout"

run_local() { env KNOSSOS_BIN="$STUBS/bin/knossos" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" "$@" 2>/dev/null; }

expect_stream() {
    label=$1; expected=$2; shift 2
    out=$("$@"); status=$?
    if [ "$status" -ne 0 ] || [ "$out" != "$expected" ]; then
        fail "$label" "status $status, output $out"
    else
        pass "$label"
    fi
}

NL='
'
expect_stream 'stream passes the progress lines in order, drops other stderr, and ends with the result' \
    "$D$NL$P${NL}rescan|$ABS_PROJ|--progress|--json|" run_local scan "$STUBS/proj" --stream
expect_stream 'a first scan streams too, its flags in either order' \
    "$D$NL$P${NL}rescan|$ABS_PROJ|--progress|--json|" run_local scan "$STUBS/proj" --first --stream
expect_stream 'the stream flag may come first' \
    "$D$NL$P${NL}rescan|$ABS_PROJ|--progress|--json|" run_local scan "$STUBS/proj" --stream --first
expect_stream 'without --stream nothing changes: no progress, no --progress' \
    "rescan|$ABS_PROJ|--json|" run_local scan "$STUBS/proj"
for args in '--stream --stream' '--stream extra' '--first --first --stream' '--stream --db=/x'; do
    # shellcheck disable=SC2086 # split on purpose: each word is one argument
    out=$(run_local scan "$STUBS/proj" $args)
    case $out in
        '{"status":"refused","by":"wrapper","reason":"'*) pass "scan refuses $args" ;;
        *) fail "scan refuses $args" "output $out" ;;
    esac
done
expect_stream 'a binary that prints nothing leaves the progress lines and no final line' \
    "$D$NL$P" env STUB_MODE=silent KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream

# The failures keep their envelopes, after the progress that came before them.
rm -f "$STUBS/bin/recorded"
expect_stream 'a scan killed by a signal ends with the killed envelope' \
    "$D$NL$P$NL"'{"status":"killed","signal":9}' env STUB_MODE=kill KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream
case $(cat "$STUBS/bin/recorded" 2>/dev/null) in
    "record-scan-failure $ABS_PROJ --class=killed --signal=9 --started-by=pane") pass 'a killed stream scan is recorded for knossos doctor' ;;
    *) fail 'a killed stream scan is recorded for knossos doctor' "recorded $(cat "$STUBS/bin/recorded" 2>/dev/null)" ;;
esac
expect_stream 'a scan that crashed ends with the crashed envelope' \
    "$D$NL$P$NL"'{"status":"crashed","exit":3}' env STUB_MODE=crash KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream

# No bound unless KNOSSOS_RUN_TIMEOUT sets one: the pane's watchdog is the bound.
rm -f "$STUBS/timeout-used"
run_local scan "$STUBS/proj" --stream >/dev/null
if [ -e "$STUBS/timeout-used" ]; then fail 'a stream scan runs without a bound by default' 'timeout was used'; else pass 'a stream scan runs without a bound by default'; fi
started=$(date +%s)
expect_stream 'KNOSSOS_RUN_TIMEOUT still bounds a stream scan, and says the bound' \
    "$D$NL$P$NL"'{"status":"timed-out","limit_s":1}' env STUB_MODE=sleep KNOSSOS_RUN_TIMEOUT=1 KNOSSOS_BIN="$STUBS/bin/knossos" PATH="$STUBS/timeoutbin:$PATH" /bin/sh "$RUN" scan "$STUBS/proj" --stream
elapsed=$(($(date +%s) - started))
if [ "$elapsed" -lt 4 ] && [ -e "$STUBS/timeout-used" ]; then pass 'the bound cuts the stream scan off at it'; else fail 'the bound cuts the stream scan off at it' "$elapsed s"; fi

# A scan that goes quiet is stopped by the wrapper itself, which can kill it:
# after KNOSSOS_STREAM_STALL_S seconds without a progress line (TERM, then KILL
# for one that ignores TERM), with the timed-out envelope marked stalled, the
# failure recorded, and no process of it left.
STALLED='{"status":"timed-out","limit_s":2,"stalled":true}'
expect_gone() {
    label=$1; pidfile=$2
    pid=$(cat "$pidfile" 2>/dev/null)
    if [ -z "$pid" ]; then
        fail "$label" 'the scan never started'
    elif kill -0 "$pid" 2>/dev/null; then
        kill -9 "$pid" 2>/dev/null
        fail "$label" "pid $pid outlived the wrapper"
    else
        pass "$label"
    fi
}
for mode in hang hangterm; do
    rm -f "$STUBS/bin/pid" "$STUBS/bin/recorded"
    started=$(date +%s)
    expect_stream "a $mode scan that goes quiet is stopped at the stall bound, its envelope marked stalled" \
        "$D$NL$P$NL$STALLED" env STUB_MODE=$mode KNOSSOS_STREAM_STALL_S=2 KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream
    elapsed=$(($(date +%s) - started))
    if [ "$elapsed" -le 8 ]; then pass "the $mode scan is stopped within the bound"; else fail "the $mode scan is stopped within the bound" "$elapsed s"; fi
    expect_gone "no $mode scan process is left behind" "$STUBS/bin/pid"
    case $(cat "$STUBS/bin/recorded" 2>/dev/null) in
        "record-scan-failure $ABS_PROJ --class=timed-out --started-by=pane") pass "the stalled $mode scan is recorded as timed-out" ;;
        *) fail "the stalled $mode scan is recorded as timed-out" "recorded $(cat "$STUBS/bin/recorded" 2>/dev/null)" ;;
    esac
done
# A dashboard streams the same way, with its options; one that goes quiet is stopped, and is silence, not a scan's failure.
expect_stream 'a dashboard streams, its options kept and --progress last' \
    "$D$NL$P${NL}dashboard|$ABS_PROJ|--fan-in-threshold=20|--boundaries=12|--progress|--json|" run_local dashboard "$STUBS/proj" --stream --fan-in-threshold=20 --boundaries=12
rm -f "$STUBS/bin/pid" "$STUBS/bin/recorded"
expect_stream 'a dashboard that goes quiet ends with no answer' \
    "$D$NL$P" env STUB_MODE=hang KNOSSOS_STREAM_STALL_S=2 KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" dashboard "$STUBS/proj" --stream
expect_gone 'no quiet dashboard process is left behind' "$STUBS/bin/pid"
if [ -e "$STUBS/bin/recorded" ]; then fail 'a quiet dashboard is not recorded as a scan failure' "$(cat "$STUBS/bin/recorded")"; else pass 'a quiet dashboard is not recorded as a scan failure'; fi
for bad in 0 abc -1 86401; do
    out=$(env KNOSSOS_STREAM_STALL_S="$bad" KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream 2>/dev/null)
    case $out in
        '{"status":"refused","by":"wrapper","reason":"KNOSSOS_STREAM_STALL_S'*) pass "KNOSSOS_STREAM_STALL_S='$bad' is refused" ;;
        *) fail "KNOSSOS_STREAM_STALL_S='$bad' is refused" "output $out" ;;
    esac
done
# Progress lines keep it going: a scan that reports every second runs past the bound.
expect_stream 'a scan that keeps reporting is not stopped' \
    "$D$NL$P${NL}rescan|$ABS_PROJ|--progress|--json|" env STUB_MODE=sleep KNOSSOS_STREAM_STALL_S=10 KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream

# Unbuffered: the first line is out while the binary still runs.
rm -f "$STUBS/bin/go"
env STUB_MODE=wait KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream > "$STUBS/live.out" 2>/dev/null &
wrapper=$!
n=0
while [ "$(head -n 1 "$STUBS/live.out" 2>/dev/null)" != "$D" ] && [ "$n" -lt 50 ]; do sleep 0.1; n=$((n + 1)); done
if [ "$(cat "$STUBS/live.out")" = "$D" ]; then pass 'a progress line is out as it is written, before the scan ends'; else fail 'a progress line is out as it is written, before the scan ends' "seen $(cat "$STUBS/live.out")"; fi
: > "$STUBS/bin/go"
wait "$wrapper"
if [ "$(tail -n 1 "$STUBS/live.out")" = "rescan|$ABS_PROJ|--progress|--json|" ]; then pass 'the held scan still ends with its result'; else fail 'the held scan still ends with its result' "$(cat "$STUBS/live.out")"; fi

# The session stopping the wrapper stops the scan with it.
rm -f "$STUBS/bin/pid"
env STUB_MODE=hold KNOSSOS_BIN="$STUBS/bin/knossos" /bin/sh "$RUN" scan "$STUBS/proj" --stream > /dev/null 2>&1 &
wrapper=$!
n=0
while [ ! -s "$STUBS/bin/pid" ] && [ "$n" -lt 50 ]; do sleep 0.1; n=$((n + 1)); done
kill -TERM "$wrapper" 2>/dev/null
wait "$wrapper"
status=$?
n=0
while kill -0 "$(cat "$STUBS/bin/pid" 2>/dev/null)" 2>/dev/null && [ "$n" -lt 30 ]; do sleep 0.1; n=$((n + 1)); done
if [ ! -s "$STUBS/bin/pid" ]; then
    fail 'a stopped stream wrapper stops its scan' 'the scan never started'
elif kill -0 "$(cat "$STUBS/bin/pid")" 2>/dev/null; then
    kill -9 "$(cat "$STUBS/bin/pid")" 2>/dev/null
    fail 'a stopped stream wrapper stops its scan' 'the scan outlived it'
elif [ "$status" -ne 0 ]; then
    fail 'a stopped stream wrapper stops its scan' "exit $status"
else
    pass 'a stopped stream wrapper stops its scan'
fi

# The container wrapper, against a docker stand-in that streams as the binary does.
mkdir -p "$STUBS/container" "$STUBS/dockerbin"
sed -e "s|__KNOSSOS_IMAGE__|img:1|" -e "s|__KNOSSOS_DATA__|/srv/data|" "$SCRIPTS/knossos-run-container.sh" > "$STUBS/container/knossos-run.sh"
cp "$SCRIPTS/guard.sh" "$SCRIPTS/run-args.sh" "$STUBS/container/"
cat > "$STUBS/dockerbin/docker" <<'STUB'
#!/bin/sh
here=${0%/*}
if [ "$1" = rm ]; then printf '%s\n' "$*" >> "$here/removed"; exit 0; fi
shift 2
while [ "$#" -gt 0 ]; do
    case "$1" in
        -v | -e | --name) shift 2 ;;
        --init | -i | --user=*) shift ;;
        *) break ;;
    esac
done
case "$*" in *record-scan-failure*) printf '%s\n' "$*" >> "$here/recorded"; exit 0 ;; esac
printf '%s\n' '{"event":"progress","stage":"commit","language":null,"done":null,"total":null,"elapsed_ms":7}' >&2
printf 'docker: a warning\n' >&2
case ${STUB_MODE:-ok} in
    kill) exit 137 ;;
    crash) exit 3 ;;
    sleep) sleep 5 ;;
    hang) printf '%s' "$$" > "$here/pid"; exec sleep 300 ;;
esac
printf '%s|' "$@"
printf '\n'
STUB
chmod +x "$STUBS/dockerbin/docker"
C='{"event":"progress","stage":"commit","language":null,"done":null,"total":null,"elapsed_ms":7}'
run_container() { env PATH="$STUBS/dockerbin:$STUBS/timeoutbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" "$@" 2>/dev/null; }

expect_stream 'container stream passes the progress lines and ends with the result' \
    "$C${NL}img:1|rescan|$ABS_PROJ|--progress|--json|" run_container scan "$STUBS/proj" --first --stream
expect_stream 'container without --stream is unchanged' \
    "img:1|rescan|$ABS_PROJ|--json|" run_container scan "$STUBS/proj"
rm -f "$STUBS/dockerbin/removed"
expect_stream 'container stream scan killed by a signal ends with the killed envelope' \
    "$C$NL"'{"status":"killed","signal":9}' env STUB_MODE=kill PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --stream
expect_stream 'container stream scan that crashed ends with the crashed envelope' \
    "$C$NL"'{"status":"crashed","exit":3}' env STUB_MODE=crash PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --stream
rm -f "$STUBS/timeout-used"
run_container scan "$STUBS/proj" --stream >/dev/null
if [ -e "$STUBS/timeout-used" ]; then fail 'a container stream scan runs without a bound by default' 'timeout was used'; else pass 'a container stream scan runs without a bound by default'; fi
rm -f "$STUBS/dockerbin/removed"
expect_stream 'KNOSSOS_RUN_TIMEOUT bounds a container stream scan, and its container is removed' \
    "$C$NL"'{"status":"timed-out","limit_s":1}' env STUB_MODE=sleep KNOSSOS_RUN_TIMEOUT=1 PATH="$STUBS/dockerbin:$STUBS/timeoutbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --stream
case $(cat "$STUBS/dockerbin/removed" 2>/dev/null) in
    'rm -f knossos-hook-'*) pass 'the timed-out container is removed by name' ;;
    *) fail 'the timed-out container is removed by name' "removed $(cat "$STUBS/dockerbin/removed" 2>/dev/null)" ;;
esac
rm -f "$STUBS/dockerbin/removed" "$STUBS/dockerbin/pid" "$STUBS/dockerbin/recorded"
expect_stream 'a container scan that goes quiet is stopped at the stall bound, its envelope marked stalled' \
    "$C$NL$STALLED" env STUB_MODE=hang KNOSSOS_STREAM_STALL_S=2 PATH="$STUBS/dockerbin:$PATH" /bin/sh "$STUBS/container/knossos-run.sh" scan "$STUBS/proj" --stream
expect_gone 'no container scan client is left behind' "$STUBS/dockerbin/pid"
case $(cat "$STUBS/dockerbin/removed" 2>/dev/null) in
    'rm -f knossos-hook-'*) pass 'the stalled container is removed by name' ;;
    *) fail 'the stalled container is removed by name' "removed $(cat "$STUBS/dockerbin/removed" 2>/dev/null)" ;;
esac
sleep 1
case $(cat "$STUBS/dockerbin/recorded" 2>/dev/null) in
    *"record-scan-failure $ABS_PROJ --class=timed-out --started-by=pane"*) pass 'the stalled container scan is recorded as timed-out' ;;
    *) fail 'the stalled container scan is recorded as timed-out' "recorded $(cat "$STUBS/dockerbin/recorded" 2>/dev/null)" ;;
esac
# The recording runs in the background; give it a moment before the scratch directory goes.
sleep 1

[ "$failures" -eq 0 ] || exit 1
