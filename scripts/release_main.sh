#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLG_FILE="${ROOT_DIR}/plugins/appdata.cleanup.plus.plg"
XML_FILE="${ROOT_DIR}/appdata.cleanup.plus.xml"
SYNC_DEV_SCRIPT="${ROOT_DIR}/scripts/sync_main_to_dev.sh"
SOURCE_BRANCH="dev"
MAIN_BRANCH="main"
SYNC_DEV=true
DRY_RUN=false
RESUME_COMMIT=""
GH_USES_WINDOWS_PATHS=false
GH_EXECUTABLE=""

print_usage() {
    cat <<'EOF'
Usage: bash scripts/release_main.sh [options]

Promote a source branch into main, build the main-channel package, create the
matching git tag, publish or update the GitHub release, verify the live raw
manifest and CA XML, and print the exact cache-busting install URL.

Options:
  --source NAME    Source branch to promote (default: dev)
  --main NAME      Main release branch to publish (default: main)
  --resume SHA     Finish publication for the exact commit already at origin/main
  --no-sync-dev    Do not run scripts/sync_main_to_dev.sh after publishing
  --dry-run        Show the planned release actions without mutating the repo
  -h, --help       Show this help
EOF
}

bootstrap_gh_command() {
    local candidate=""

    if command -v gh >/dev/null 2>&1; then
        candidate="$(command -v gh)"
        case "${candidate}" in
            *.exe) GH_USES_WINDOWS_PATHS=true ;;
        esac
        return 0
    fi

    if command -v gh.exe >/dev/null 2>&1; then
        GH_USES_WINDOWS_PATHS=true
        gh() {
            gh.exe "$@"
        }
        return 0
    fi

    for candidate in \
        "/mnt/c/Program Files/GitHub CLI/gh.exe" \
        "/c/Program Files/GitHub CLI/gh.exe"
    do
        if [ -x "${candidate}" ]; then
            GH_USES_WINDOWS_PATHS=true
            GH_EXECUTABLE="${candidate}"
            gh() {
                "${GH_EXECUTABLE}" "$@"
            }
            return 0
        fi
    done

    return 1
}

require_commands() {
    local missing=()
    local cmd=""
    for cmd in "$@"; do
        if ! command -v "$cmd" >/dev/null 2>&1; then
            missing+=("$cmd")
        fi
    done
    if [ "${#missing[@]}" -gt 0 ]; then
        echo "ERROR: Missing required commands: ${missing[*]}" >&2
        exit 1
    fi
}

require_clean_worktree() {
    local unstaged_dirty=0
    local staged_dirty=0

    git update-index -q --refresh || true

    # Shared Windows/WSL checkouts can surface CRLF-only noise in `git status`.
    if ! git diff --quiet --ignore-cr-at-eol --ignore-space-at-eol; then
        unstaged_dirty=1
    fi
    if ! git diff --cached --quiet --ignore-cr-at-eol --ignore-space-at-eol; then
        staged_dirty=1
    fi

    if [ "${unstaged_dirty}" -ne 0 ] || [ "${staged_dirty}" -ne 0 ]; then
        echo "ERROR: Working tree has uncommitted changes. Commit or stash them first." >&2
        exit 1
    fi
    if [ -n "$(git ls-files --others --exclude-standard)" ]; then
        echo "ERROR: Working tree has untracked files. Commit, move, or remove them first." >&2
        exit 1
    fi
}

extract_manifest_version() {
    sed -n 's/^<!ENTITY version "\([^"]*\)".*/\1/p' "${PLG_FILE}" | head -n1
}

extract_release_notes() {
    local version="${1:-}"
    if [ -z "${version}" ]; then
        return 1
    fi
    awk -v marker="###${version}" '
        { sub(/\r$/, "") }
        $0 == marker { in_block = 1; next }
        in_block && /^###/ { exit }
        in_block { print }
    ' "${PLG_FILE}"
}

assert_release_notes_ready() {
    local version="${1:-}"
    local notes="${2:-}"
    local placeholder="- Maintenance: Refresh package metadata and build artifacts"
    if [ -z "${notes}" ]; then
        echo "ERROR: Missing changelog notes for ${version} in ${PLG_FILE}." >&2
        exit 1
    fi
    if [ "${notes}" = "${placeholder}" ]; then
        echo "ERROR: ${version} still uses the placeholder changelog entry." >&2
        echo "Update the top ###${version} block in ${PLG_FILE} with the real release notes, then rerun." >&2
        exit 1
    fi
}

ensure_local_branch() {
    local branch_name="${1:-}"
    if git show-ref --verify --quiet "refs/heads/${branch_name}"; then
        return
    fi
    if git show-ref --verify --quiet "refs/remotes/origin/${branch_name}"; then
        git checkout -b "${branch_name}" "origin/${branch_name}"
        return
    fi
    echo "ERROR: Missing local and remote branch: ${branch_name}" >&2
    exit 1
}

extract_remote_slug() {
    local remote_url=""
    remote_url="$(git config --get remote.origin.url 2>/dev/null || true)"

    if [[ "${remote_url}" =~ github\.com[:/]([^/]+/[^/.]+)(\.git)?$ ]]; then
        printf '%s\n' "${BASH_REMATCH[1]}"
        return
    fi

    echo "ERROR: Could not determine the GitHub slug from origin: ${remote_url}" >&2
    exit 1
}

resolve_github_token_from_git_credentials() {
    if ! command -v git >/dev/null 2>&1; then
        return 1
    fi

    printf 'protocol=https\nhost=github.com\n\n' |
        git credential fill 2>/dev/null |
        sed -n 's/^password=//p' |
        head -n1
}

gh_can_access_api() {
    gh api user >/dev/null 2>&1
}

ensure_gh_auth() {
    local token=""

    if gh_can_access_api; then
        return 0
    fi

    if [ -n "${GH_TOKEN:-}" ] || [ -n "${GITHUB_TOKEN:-}" ]; then
        export GH_TOKEN="${GH_TOKEN:-${GITHUB_TOKEN:-}}"
        if gh_can_access_api; then
            return 0
        fi
    fi

    token="$(resolve_github_token_from_git_credentials || true)"
    if [ -n "${token}" ]; then
        export GH_TOKEN="${token}"
        if gh_can_access_api; then
            return 0
        fi
    fi

    echo "ERROR: GitHub CLI is not authenticated." >&2
    echo "Run 'gh auth login' or configure github.com credentials that Git can resolve via 'git credential fill'." >&2
    exit 1
}

fetch_url_with_retry() {
    local url="${1:-}"
    local attempts="${2:-10}"
    local delay_seconds="${3:-2}"
    local expected_text="${4:-}"
    local attempt=1
    local content=""

    while [ "${attempt}" -le "${attempts}" ]; do
        if content="$(curl -fsSL "${url}" 2>/dev/null)"; then
            if [ -z "${expected_text}" ] || [[ "${content}" == *"${expected_text}"* ]]; then
                printf '%s' "${content}"
                return 0
            fi
        fi
        sleep "${delay_seconds}"
        attempt=$((attempt + 1))
    done

    return 1
}

verify_remote_release_metadata() {
    local remote_slug="${1:-}"
    local branch_name="${2:-}"
    local version="${3:-}"
    local commit_hash="${4:-}"
    local manifest_url="https://raw.githubusercontent.com/${remote_slug}/${branch_name}/plugins/appdata.cleanup.plus.plg"
    local xml_url="https://raw.githubusercontent.com/${remote_slug}/${branch_name}/appdata.cleanup.plus.xml"
    local commit_manifest_url="https://raw.githubusercontent.com/${remote_slug}/${commit_hash}/plugins/appdata.cleanup.plus.plg"
    local manifest_content=""
    local xml_content=""

    manifest_content="$(fetch_url_with_retry "${manifest_url}" 12 5 "<!ENTITY version \"${version}\">")" || {
        echo "ERROR: Failed to fetch the live manifest: ${manifest_url}" >&2
        exit 1
    }

    xml_content="$(fetch_url_with_retry "${xml_url}" 12 5 "<PluginURL>https://raw.githubusercontent.com/${remote_slug}/${branch_name}/plugins/appdata.cleanup.plus.plg</PluginURL>")" || {
        echo "ERROR: Failed to fetch the live CA XML: ${xml_url}" >&2
        exit 1
    }

    if ! fetch_url_with_retry "${commit_manifest_url}" 5 1 >/dev/null; then
        echo "ERROR: Failed to fetch the cache-busting manifest URL: ${commit_manifest_url}" >&2
        exit 1
    fi

    if [[ "${manifest_content}" != *"<!ENTITY version \"${version}\">"* ]]; then
        echo "ERROR: Live manifest is not serving version ${version} yet." >&2
        exit 1
    fi

    if [[ "${manifest_content}" != *"/${branch_name}/plugins/&name;.plg"* ]]; then
        echo "ERROR: Live manifest pluginURL is not pointing at ${branch_name}." >&2
        exit 1
    fi

    if [[ "${xml_content}" != *"<PluginURL>https://raw.githubusercontent.com/${remote_slug}/${branch_name}/plugins/appdata.cleanup.plus.plg</PluginURL>"* ]]; then
        echo "ERROR: Live CA XML PluginURL is not pointing at ${branch_name}." >&2
        exit 1
    fi
}

while [[ $# -gt 0 ]]; do
    case "${1:-}" in
        --source)
            if [ -z "${2:-}" ]; then
                echo "ERROR: --source requires a branch name." >&2
                exit 1
            fi
            SOURCE_BRANCH="${2:-}"
            shift
            ;;
        --main)
            if [ -z "${2:-}" ]; then
                echo "ERROR: --main requires a branch name." >&2
                exit 1
            fi
            MAIN_BRANCH="${2:-}"
            shift
            ;;
        --no-sync-dev)
            SYNC_DEV=false
            ;;
        --resume)
            RESUME_COMMIT="${2:-}"
            if ! [[ "${RESUME_COMMIT}" =~ ^[0-9a-f]{40}$ ]]; then
                echo "ERROR: --resume requires the full published commit SHA." >&2
                exit 1
            fi
            shift
            ;;
        --dry-run)
            DRY_RUN=true
            ;;
        -h|--help)
            print_usage
            exit 0
            ;;
        *)
            echo "ERROR: Unknown argument: ${1}" >&2
            print_usage >&2
            exit 1
            ;;
    esac
    shift
done

bootstrap_gh_command || true
require_commands git gh bash grep sed awk mktemp curl
cd "${ROOT_DIR}"

REMOTE_SLUG="$(extract_remote_slug)"
git fetch origin "${MAIN_BRANCH}" "${SOURCE_BRANCH}" --tags
REMOTE_SOURCE_REF="origin/${SOURCE_BRANCH}"
REMOTE_MAIN_REF="origin/${MAIN_BRANCH}"

if [ -n "${RESUME_COMMIT}" ]; then
    if [ "$(git rev-parse "${REMOTE_MAIN_REF}")" != "${RESUME_COMMIT}" ]; then
        echo "ERROR: --resume must match the current published ${REMOTE_MAIN_REF} commit." >&2
        exit 1
    fi
    if [ "${DRY_RUN}" = true ]; then
        echo "Would validate and finish publication for ${REMOTE_MAIN_REF} at ${RESUME_COMMIT}."
        exit 0
    fi
fi

if [ "${DRY_RUN}" = true ]; then
    CURRENT_VERSION="$(extract_manifest_version || true)"
    NEXT_VERSION="$(bash "${ROOT_DIR}/pkg_build.sh" --branch "${MAIN_BRANCH}" --dry-run | sed -n 's/^Version: //p' | head -n1 || true)"
    echo "Dry run: no files will be written."
    echo "Source branch: ${SOURCE_BRANCH}"
    echo "Fetched source ref: ${REMOTE_SOURCE_REF} ($(git rev-parse "${REMOTE_SOURCE_REF}"))"
    echo "Local source ref: ${SOURCE_BRANCH} ($(git rev-parse "${SOURCE_BRANCH}" 2>/dev/null || echo missing))"
    echo "Main branch: ${MAIN_BRANCH}"
    echo "Remote slug: ${REMOTE_SLUG}"
    echo "Current manifest version: ${CURRENT_VERSION}"
    echo "Next main build version: ${NEXT_VERSION}"
    echo "Planned actions:"
    echo "  1. Fast-forward ${MAIN_BRANCH} to origin/${MAIN_BRANCH}"
    echo "  2. Fast-forward merge ${REMOTE_SOURCE_REF} into ${MAIN_BRANCH}"
    echo "  3. Build main-channel package metadata via pkg_build.sh"
    echo "  4. Create or verify tag v<version> at the release commit"
    echo "  5. Create or update the matching GitHub release from the top ###<version> manifest notes"
    echo "  6. Verify the live raw manifest and CA XML on ${MAIN_BRANCH}"
    echo "  7. Print the cache-busting install command for the release commit"
    if [ "${SYNC_DEV}" = true ] && [ "${SOURCE_BRANCH}" = "dev" ] && [ -f "${SYNC_DEV_SCRIPT}" ]; then
        echo "  8. Run scripts/sync_main_to_dev.sh to return to dev and keep branch metadata aligned"
    fi
    exit 0
fi

require_clean_worktree
ensure_gh_auth
START_BRANCH="$(git rev-parse --abbrev-ref HEAD 2>/dev/null || true)"

ensure_local_branch "${SOURCE_BRANCH}"
ensure_local_branch "${MAIN_BRANCH}"

git checkout "${MAIN_BRANCH}"
git merge --ff-only "${REMOTE_MAIN_REF}"
if [ "$(git rev-parse HEAD)" != "$(git rev-parse "${REMOTE_MAIN_REF}")" ]; then
    echo "ERROR: Local ${MAIN_BRANCH} differs from ${REMOTE_MAIN_REF} after fast-forward." >&2
    exit 1
fi

if [ -z "${RESUME_COMMIT}" ]; then
    if git merge-base --is-ancestor "${REMOTE_SOURCE_REF}" "${MAIN_BRANCH}"; then
        echo "ERROR: ${REMOTE_SOURCE_REF} does not contain new commits beyond ${MAIN_BRANCH}." >&2
        echo "For interrupted publication of the current release, use --resume $(git rev-parse HEAD)." >&2
        exit 1
    fi
    git merge --ff-only "${REMOTE_SOURCE_REF}"
    bash "${ROOT_DIR}/pkg_build.sh" --branch "${MAIN_BRANCH}"
fi

APPDATA_CLEANUP_PLUS_EXPECT_PLUGIN_BRANCH="${MAIN_BRANCH}" bash "${ROOT_DIR}/scripts/release_guard.sh"
bash "${ROOT_DIR}/scripts/test_package_source_parity.sh"

VERSION="$(extract_manifest_version)"
if ! [[ "${VERSION}" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]{2,}$ ]]; then
    echo "ERROR: Failed to parse a release version from ${PLG_FILE}." >&2
    exit 1
fi
if [ -n "${RESUME_COMMIT}" ] && [ "$(git log -1 --format=%s)" != "Release ${VERSION} to ${MAIN_BRANCH}" ]; then
    echo "ERROR: The requested commit is not the release commit for ${VERSION} on ${MAIN_BRANCH}." >&2
    exit 1
fi

NOTES="$(extract_release_notes "${VERSION}")"
assert_release_notes_ready "${VERSION}" "${NOTES}"

ARCHIVE_FILE="${ROOT_DIR}/archive/appdata.cleanup.plus-${VERSION}-x86_64-1.txz"
if [ ! -f "${ARCHIVE_FILE}" ]; then
    echo "ERROR: Expected release archive is missing: ${ARCHIVE_FILE}" >&2
    exit 1
fi

if [ -z "${RESUME_COMMIT}" ]; then
    git add "${PLG_FILE}" "${XML_FILE}" "${ARCHIVE_FILE}"
    if git diff --cached --quiet; then
        echo "ERROR: Release build produced no staged changes." >&2
        exit 1
    fi
    git commit -m "Release ${VERSION} to ${MAIN_BRANCH}"
fi

RELEASE_TAG="v${VERSION}"
HEAD_COMMIT="$(git rev-parse HEAD)"
if git rev-parse -q --verify "refs/tags/${RELEASE_TAG}" >/dev/null 2>&1; then
    TAG_COMMIT="$(git rev-list -n1 "${RELEASE_TAG}")"
    if [ "${TAG_COMMIT}" != "${HEAD_COMMIT}" ]; then
        echo "ERROR: Existing tag ${RELEASE_TAG} points to ${TAG_COMMIT}, expected ${HEAD_COMMIT}." >&2
        exit 1
    fi
else
    git tag -a "${RELEASE_TAG}" "${HEAD_COMMIT}" -m "Release ${VERSION}"
fi

NOTES_FILE="$(mktemp)"
trap 'rm -f "${NOTES_FILE}"' EXIT
printf '%s\n' "${NOTES}" > "${NOTES_FILE}"
GH_NOTES_FILE="${NOTES_FILE}"
if [ "${GH_USES_WINDOWS_PATHS}" = true ] && command -v wslpath >/dev/null 2>&1; then
    GH_NOTES_FILE="$(wslpath -w "${NOTES_FILE}")"
fi

if [ -z "${RESUME_COMMIT}" ]; then
    git push origin "${MAIN_BRANCH}"
fi
PUBLISHED_COMMIT="$(git ls-remote --exit-code origin "refs/heads/${MAIN_BRANCH}" | cut -f1)"
if [ "${PUBLISHED_COMMIT}" != "${HEAD_COMMIT}" ]; then
    echo "ERROR: Published ${MAIN_BRANCH} changed before tag and release finalization." >&2
    exit 1
fi
echo "Published commit: ${HEAD_COMMIT}. Resume interrupted publication with --resume ${HEAD_COMMIT}."
git push origin "${RELEASE_TAG}"

if gh release view "${RELEASE_TAG}" >/dev/null 2>&1; then
    gh release edit "${RELEASE_TAG}" --title "${VERSION}" --notes-file "${GH_NOTES_FILE}"
else
    gh release create "${RELEASE_TAG}" --verify-tag --title "${VERSION}" --notes-file "${GH_NOTES_FILE}"
fi

verify_remote_release_metadata "${REMOTE_SLUG}" "${MAIN_BRANCH}" "${VERSION}" "${HEAD_COMMIT}"

RELEASE_URL="https://github.com/${REMOTE_SLUG}/releases/tag/${RELEASE_TAG}"
CACHE_BUSTING_URL="https://raw.githubusercontent.com/${REMOTE_SLUG}/${HEAD_COMMIT}/plugins/appdata.cleanup.plus.plg"

if [ "${SYNC_DEV}" = true ] && [ "${SOURCE_BRANCH}" = "dev" ] && [ -f "${SYNC_DEV_SCRIPT}" ]; then
    bash "${SYNC_DEV_SCRIPT}"
    git push origin "${SOURCE_BRANCH}"
    if [ -n "${START_BRANCH}" ] && [ "${START_BRANCH}" != "${SOURCE_BRANCH}" ]; then
        git checkout "${START_BRANCH}"
    fi
elif [ -n "${START_BRANCH}" ] && [ "${START_BRANCH}" != "${MAIN_BRANCH}" ]; then
    git checkout "${START_BRANCH}"
fi

echo "Published ${VERSION} on ${MAIN_BRANCH} with tag ${RELEASE_TAG}."
echo "Release URL: ${RELEASE_URL}"
echo "Cache-busting install command:"
echo "plugin install ${CACHE_BUSTING_URL}"
