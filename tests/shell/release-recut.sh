#!/bin/sh
# tools/release-recut reverts a release commit that was never tagged, opens the
# pull request and labels the release pull request abandoned, and refuses any
# other state. Each case builds a small repository with a bare remote; gh is a
# stub that records what it was asked and answers the pull request lookup from
# STUB_PR.
set -u
# shellcheck source=tests/shell/lib/scratch.sh
. "$(dirname -- "$0")/lib/scratch.sh"
HERE="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)"
CHECK="${RELEASE_RECUT_CHECK:-$HERE/../../tools/release-recut}"
failures=0
work="$(mktemp -d)"
mkdir "$work/bin"
cat >"$work/bin/gh" <<'EOF'
#!/bin/sh
printf '%s\n' "$*" >>"$STUB_LOG"
case "$*" in
    "api repos/"*"/commits/"*"/pulls --jq .[0].number")
        [ "$STUB_PR" != FAIL ] || exit 1
        printf '%s\n' "$STUB_PR"
        ;;
esac
EOF
chmod +x "$work/bin/gh"
STUB_LOG="$work/calls"
export STUB_LOG
GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.invalid
GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.invalid
export GIT_AUTHOR_NAME GIT_AUTHOR_EMAIL GIT_COMMITTER_NAME GIT_COMMITTER_EMAIL

# release VERSION SUBJECT: commits the version files at VERSION.
release() {
    printf '%s\n' "$1" >version.txt
    printf '{\n  ".": "%s"\n}\n' "$1" >.release-please-manifest.json
    printf '# Changelog\n\n## %s\n' "$1" >>CHANGELOG.md
    git add -A && git commit -q -m "$2"
}

# fixture: a main at 0.9.0, tagged and pushed, then the 1.0.0 release commit
# and a fix after it, with nothing tagged for 1.0.0.
fixture() {
    rm -rf "$work/repo" "$work/remote.git"
    git init -q --bare "$work/remote.git"
    git init -q -b main "$work/repo"
    cd "$work/repo" || exit 1
    git remote add origin "$work/remote.git"
    : >CHANGELOG.md
    release 0.9.0 'chore(main): release 0.9.0 (#1)'
    git tag v0.9.0
    release 1.0.0 'chore(main): release 1.0.0 (#2)'
    printf 'fix\n' >fix.txt
    git add fix.txt && git commit -q -m 'fix(ci): the fix the gate needed (#3)'
    git push -q origin main --tags
}

# run expected-status pr [arguments]: runs the script in the fixture, output in
# $work/out and the gh calls in $work/calls.
run() {
    want=$1 STUB_PR=$2
    export STUB_PR
    shift 2
    : >"$work/calls"
    PATH="$work/bin:$PATH" sh "$CHECK" --repo AraneaDev/knossos "$@" >"$work/out" 2>&1
    status=$?
    [ "$status" -eq "$want" ]
}
ok() { printf 'ok   %s\n' "$1"; }
bad() {
    printf 'FAIL %s (status %s)\n' "$1" "$status"
    sed 's/^/     out: /' "$work/out"
    sed 's/^/     gh:  /' "$work/calls"
    failures=$((failures + 1))
}
says() { grep -qF -- "$1" "$work/out"; }
asked() { grep -qxF -- "$1" "$work/calls"; }

fixture
head=$(git rev-parse HEAD)
label='dry run: names every step and changes nothing'
if run 0 621 --dry-run &&
    says 'release-recut: 1.0.0 was never tagged' &&
    says 'dry run: git switch -c chore/recut-1.0.0' &&
    says 'dry run: gh pr create --repo AraneaDev/knossos --base main --head chore/recut-1.0.0 --title chore: put the version files back to 0.9.0 until 1.0.0 is released' &&
    says 'dry run: gh api -X POST repos/AraneaDev/knossos/issues/621/labels -f labels[]=autorelease: abandoned' &&
    [ "$(git rev-parse HEAD)" = "$head" ] && [ "$(git branch --show-current)" = main ] &&
    ! grep -qv '/commits/.*/pulls' "$work/calls"; then
    ok "$label"
else bad "$label"; fi

label='for real: the branch puts the version files back and keeps the fix'
if run 0 621 &&
    [ "$(git branch --show-current)" = chore/recut-1.0.0 ] &&
    [ "$(cat version.txt)" = 0.9.0 ] &&
    grep -qF '".": "0.9.0"' .release-please-manifest.json &&
    ! grep -qxF '## 1.0.0' CHANGELOG.md && [ -f fix.txt ] &&
    git log -1 --format=%B | grep -qF 'With the files at 0.9.0 it diffs from v0.9.0 again.' &&
    git ls-remote --exit-code origin refs/heads/chore/recut-1.0.0 >/dev/null &&
    asked 'api -X DELETE repos/AraneaDev/knossos/issues/621/labels/autorelease:%20pending' &&
    asked 'api -X POST repos/AraneaDev/knossos/issues/621/labels -f labels[]=autorelease: abandoned'; then
    ok "$label"
else bad "$label"; fi

fixture
git push -q origin main:refs/tags/v1.0.0
label='a version that is tagged is refused'
if run 1 621 --dry-run && says 'v1.0.0 is tagged'; then ok "$label"; else bad "$label"; fi

fixture
release 1.0.1 'chore: a hand bump'
label='a last version.txt change that is not the release commit is refused'
if run 1 621 --dry-run && says 'is not the 1.0.1 release commit'; then ok "$label"; else bad "$label"; fi

fixture
printf 'dirty\n' >>fix.txt
label='uncommitted changes are refused'
if run 1 621 --dry-run && says 'uncommitted changes'; then ok "$label"; else bad "$label"; fi

fixture
git switch -q -c elsewhere
label='a branch other than main is refused'
if run 1 621 --dry-run && says 'run it on main'; then ok "$label"; else bad "$label"; fi

fixture
label='no pull request for the release commit: exits 1 and says to label by hand'
if run 1 null --dry-run && says "label the Release PR 'autorelease: abandoned' by hand"; then
    ok "$label"
else bad "$label"; fi

label='a missing --repo is a usage error'
: >"$work/calls"
PATH="$work/bin:$PATH" sh "$CHECK" --dry-run >"$work/out" 2>&1
status=$?
if [ "$status" -eq 2 ]; then ok "$label"; else bad "$label"; fi

cd "$HERE" || exit 1
[ "$failures" -eq 0 ]
