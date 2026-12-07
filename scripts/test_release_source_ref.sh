#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RELEASE_SCRIPT="${ROOT_DIR}/scripts/release_main.sh"
SYNC_SCRIPT="${ROOT_DIR}/scripts/sync_main_to_dev.sh"

fail() {
    echo "ERROR: $*" >&2
    exit 1
}

grep -Fq 'REMOTE_SOURCE_REF="origin/${SOURCE_BRANCH}"' "${RELEASE_SCRIPT}" || fail "Release flow must define the fetched remote source ref."
grep -Fq 'git merge --ff-only "${REMOTE_SOURCE_REF}"' "${RELEASE_SCRIPT}" || fail "Release flow must merge the fetched remote source ref."
grep -Fq 'git merge-base --is-ancestor "${REMOTE_SOURCE_REF}" "${MAIN_BRANCH}"' "${RELEASE_SCRIPT}" || fail "Release flow must compare main with the fetched remote source ref."

if grep -Fq 'git merge --ff-only "${SOURCE_BRANCH}"' "${RELEASE_SCRIPT}"; then
    fail "Release flow must not merge a potentially stale local source branch."
fi

grep -Fq 'git merge --ff-only "${MAIN_REF}"' "${SYNC_SCRIPT}" || fail "Main-to-dev sync must preserve linear history."
if grep -Fq -- '--no-ff' "${SYNC_SCRIPT}"; then
    fail "Main-to-dev sync must not create a merge commit."
fi

grep -Fq 'GH_USES_WINDOWS_PATHS=true' "${RELEASE_SCRIPT}" || fail "Release flow must detect the Windows GitHub CLI fallback."
grep -Fq 'GH_NOTES_FILE="$(wslpath -w "${NOTES_FILE}")"' "${RELEASE_SCRIPT}" || fail "Release notes must be translated for Windows GitHub CLI paths."
grep -Fq -- '--notes-file "${GH_NOTES_FILE}"' "${RELEASE_SCRIPT}" || fail "GitHub releases must use the translated notes path."

# Run the actual helpers with synthetic responses; do not contact GitHub or wait.
(
    probe_dir="$(mktemp -d)"
    trap 'rm -rf "$probe_dir"' EXIT
    # Extract only the tested helpers, not the script's publication commands.
    # shellcheck disable=SC1090
    source <(sed -n '/^fetch_url_with_retry() {/,/^}/p' "$RELEASE_SCRIPT")
    # shellcheck disable=SC1090
    source <(sed -n '/^extract_release_notes() {/,/^}/p' "$RELEASE_SCRIPT")
    curl() {
        if [ ! -f "$probe_dir/requested" ]; then
            touch "$probe_dir/requested"
            printf '%s' 'stale manifest'
        else
            printf '%s' 'expected manifest'
        fi
    }
    sleep() { :; }
    [[ "$(fetch_url_with_retry fixture 2 0 'expected manifest')" = 'expected manifest' ]] || fail "Successful stale responses must be retried."
    if fetch_url_with_retry fixture 2 0 'missing version' >/dev/null; then
        fail "Verification must fail when the expected content never appears."
    fi
    PLG_FILE="$probe_dir/notes.plg"
    printf '###fixture\r\nFirst paragraph\r\n\r\n**Section**\r\n\r\n- Item\r\n###previous\r\n' > "$PLG_FILE"
    [[ "$(extract_release_notes fixture)" = $'First paragraph\n\n**Section**\n\n- Item' ]] || fail "Release notes must preserve paragraph spacing on Windows."
)

# Rehearse an interrupted publication against an isolated Git remote and CLI stubs.
(
    probe_dir="$(mktemp -d)"
    trap 'rm -rf "$probe_dir"' EXIT
    fixture="$probe_dir/checkout"
    mkdir -p "$fixture/plugins" "$fixture/scripts" "$probe_dir/bin" \
        "$fixture/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus"
    cp "$ROOT_DIR/pkg_build.sh" "$ROOT_DIR/appdata.cleanup.plus.xml" "$fixture/"
    cp "$ROOT_DIR/plugins/appdata.cleanup.plus.plg" "$fixture/plugins/"
    cp "$ROOT_DIR/scripts/"{release_main,sync_main_to_dev,release_guard,test_package_source_parity,ensure_plg_changes_entry}.sh \
        "$ROOT_DIR/scripts/validate_plugin_xml.php" "$fixture/scripts/"
    mkdir "$fixture/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include"
    cp "$ROOT_DIR/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/plugin-description.php" \
        "$fixture/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/include/"
    printf '%s\n' 'Synthetic package content' > "$fixture/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/README.md"
    git init -q --bare "$probe_dir/remote"
    git -C "$fixture" init -q -b main
    git -C "$fixture" config user.name "Release Fixture"
    git -C "$fixture" config user.email "fixture@example.invalid"
    git -C "$fixture" remote add origin https://github.com/alexphillips-dev/Appdata-Cleanup-Plus.git
    git -C "$fixture" config "url.file://$probe_dir/remote.insteadOf" https://github.com/alexphillips-dev/Appdata-Cleanup-Plus.git
    export GIT_ALLOW_PROTOCOL=file ACP_RELEASE_FIXTURE="$probe_dir"
    git -C "$fixture" add pkg_build.sh plugins scripts source appdata.cleanup.plus.xml
    git -C "$fixture" commit -qm 'Fixture base'
    git -C "$fixture" push -q origin main
    original_main="$(git -C "$fixture" rev-parse HEAD)"
    git -C "$fixture" switch -qc dev
    printf '%s\n' 'Synthetic source change' >> "$fixture/source/appdata.cleanup.plus/usr/local/emhttp/plugins/appdata.cleanup.plus/README.md"
    git -C "$fixture" commit -qam 'Fixture source change'
    git -C "$fixture" push -q origin dev

    cat > "$probe_dir/bin/gh" <<'GH'
#!/usr/bin/env bash
set -euo pipefail
case "$1:$2" in
    api:user) exit 0 ;;
    release:view) test -f "$ACP_RELEASE_FIXTURE/release" ;;
    release:create|release:edit)
        if [ -f "$ACP_RELEASE_FIXTURE/fail" ]; then exit 37; fi
        printf '%s\n' "$3" > "$ACP_RELEASE_FIXTURE/release"
        ;;
    *) exit 2 ;;
esac
GH
    cat > "$probe_dir/bin/curl" <<'CURL'
#!/usr/bin/env bash
set -euo pipefail
prefix='https://raw.githubusercontent.com/alexphillips-dev/Appdata-Cleanup-Plus/'
url="${!#}"
[[ "$url" == "$prefix"* ]] || exit 2
resource="${url#"$prefix"}"
git --git-dir="$ACP_RELEASE_FIXTURE/remote" show "${resource%%/*}:${resource#*/}"
CURL
    chmod 0755 "$probe_dir/bin/"{gh,curl}
    export PATH="$probe_dir/bin:$PATH"
    unset APPDATA_CLEANUP_PLUS_VERSION_OVERRIDE APPDATA_CLEANUP_PLUS_BUILD_BRANCH GITHUB_REF_NAME
    export APPDATA_CLEANUP_PLUS_CHANGE_NOTES='Exercise interruption after branch publication.'
    touch "$probe_dir/fail"

    if bash "$fixture/scripts/release_main.sh" > "$probe_dir/first.log" 2>&1; then
        fail "The synthetic publication failure must surface."
    fi
    release_commit="$(git --git-dir="$probe_dir/remote" rev-parse refs/heads/main)"
    if [ "$release_commit" = "$original_main" ] || [ -f "$probe_dir/release" ]; then
        cat "$probe_dir/first.log" >&2
        fail "The interruption must happen after the main push and before release publication."
    fi
    rm -f "$probe_dir/fail"
    if bash "$fixture/scripts/release_main.sh" --resume "$original_main" > "$probe_dir/wrong.log" 2>&1; then
        fail "A different main commit must not be resumable."
    fi
    [ ! -f "$probe_dir/release" ] || fail "Rejecting a stale commit must leave the release untouched."

    # Simulate interruption after the dev fast-forward but before metadata is rebuilt.
    git -C "$fixture" branch -f dev "$release_commit"
    if ! bash "$fixture/scripts/release_main.sh" --resume "$release_commit" > "$probe_dir/resume.log" 2>&1; then
        cat "$probe_dir/resume.log" >&2
        fail "The exact published release must be resumable."
    fi
    version="$(sed -n 's/^<!ENTITY version "\([^"]*\)".*/\1/p' "$fixture/plugins/appdata.cleanup.plus.plg")"
    [[ "$(cat "$probe_dir/release")" == "v$version" ]] || fail "Resume must publish the original release version."
    [[ "$(git --git-dir="$probe_dir/remote" rev-parse refs/heads/main)" == "$release_commit" ]] || fail "Resume must preserve the exact main commit."
    [[ "$(git --git-dir="$probe_dir/remote" rev-list -n1 "v$version")" == "$release_commit" ]] || fail "The release tag must point at the pinned commit."
    git --git-dir="$probe_dir/remote" show refs/heads/dev:plugins/appdata.cleanup.plus.plg > "$probe_dir/dev.plg"
    grep -Fq '/dev/plugins/&name;.plg' "$probe_dir/dev.plg" || fail "Dev must be published with dev-channel metadata after resume."
)
echo "test_release_source_ref: release refs, isolated publication recovery, synchronization, note formatting and stale-response retries passed."
