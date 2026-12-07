#!/usr/bin/env bash
#
# Release ChangeTrail to the WordPress.org plugin SVN repository.
#
#   bin/release-wordpress-org.sh [--dry-run] [--build-only] [--help]
#
# Steps: check versions -> build -> svn checkout/update -> sync trunk and assets
# -> svn add/rm -> svn cp trunk tags/<version> -> show status -> confirm -> svn commit.
# Credentials: WPORG_USER / WPORG_PASSWORD from the environment or from .env in the
# project root (git-ignored). Without a password, svn asks for it when committing.
#
# Works with the macOS system bash (3.2).

set -euo pipefail

PLUGIN_SLUG="kovalenko-admin-change-audit"
MAIN_FILE="activity-logger-site-owners.php"

ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_ROOT="$ROOT_DIR/wordpress-org-build"
BUILD_TRUNK="$BUILD_ROOT/trunk"
BUILD_ASSETS="$BUILD_ROOT/assets"
STAGE_ROOT="$BUILD_ROOT/package"
STAGE_DIR="$STAGE_ROOT/$PLUGIN_SLUG"
ZIP_PATH="$BUILD_ROOT/$PLUGIN_SLUG.zip"

SVN_URL="${SVN_URL:-https://plugins.svn.wordpress.org/$PLUGIN_SLUG}"
SVN_DIR="${SVN_DIR:-$HOME/svn/$PLUGIN_SLUG}"

DRY_RUN=0
BUILD_ONLY=0

if [ -t 1 ]; then
    C_RED=$'\033[31m'; C_YEL=$'\033[33m'; C_GRN=$'\033[32m'; C_BLD=$'\033[1m'; C_OFF=$'\033[0m'
else
    C_RED=''; C_YEL=''; C_GRN=''; C_BLD=''; C_OFF=''
fi

info() { printf '%s==>%s %s\n' "$C_BLD" "$C_OFF" "$*"; }
ok()   { printf '%s ok%s %s\n' "$C_GRN" "$C_OFF" "$*"; }
warn() { printf '%swarning:%s %s\n' "$C_YEL" "$C_OFF" "$*" >&2; }
die()  { printf '%serror:%s %s\n' "$C_RED" "$C_OFF" "$*" >&2; exit 1; }

usage() {
    cat <<USAGE
Usage: bin/release-wordpress-org.sh [--dry-run] [--build-only] [--help]

Builds the plugin and releases it to WordPress.org SVN:
  1. reads the version from $MAIN_FILE and checks it equals "Stable tag" in readme.txt
  2. aborts if tags/<version> already exists in SVN
  3. warns (and asks) if the git tree is dirty or the branch is not main
  4. builds the package into wordpress-org-build/ (trunk/, assets/, zip)
  5. checks out (first time) or updates the SVN working copy
  6. syncs the built trunk (rsync --delete) and the wordpress.org assets
     (banners, icons, screenshots; sets svn:mime-type for png/jpg/gif/svg)
  7. svn add / svn rm, then svn cp trunk tags/<version>
  8. shows svn status, asks for confirmation and commits "Release <version>"

Options:
  --dry-run   do everything up to the commit, show what would be committed,
              then undo the local SVN changes. Nothing is sent to WordPress.org.
  --build-only  only build wordpress-org-build/ and the zip
                (wordpress-org-build/$PLUGIN_SLUG-<version>.zip); no SVN at all
  -h, --help  show this help

Environment:
  SVN_DIR     SVN working copy (default: ~/svn/$PLUGIN_SLUG)
  SVN_URL     SVN repository (default: https://plugins.svn.wordpress.org/$PLUGIN_SLUG)
  WPORG_USER      WordPress.org username for the commit (asked if not set)
  WPORG_PASSWORD  WordPress.org SVN password (Profile > Account & Security >
                  SVN password); svn asks for it if not set
  ENV_FILE        file to read these from (default: <project>/.env, git-ignored)

The password is passed to svn on stdin and is not cached by svn.
USAGE
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) DRY_RUN=1 ;;
        --build-only) BUILD_ONLY=1 ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; die "unknown option: $1" ;;
    esac
    shift
done

# Load WPORG_USER / WPORG_PASSWORD from .env (KEY=VALUE lines; not executed as shell).
# Values already set in the environment win.
ENV_FILE="${ENV_FILE:-$ROOT_DIR/.env}"
if [ -f "$ENV_FILE" ]; then
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        case "$line" in ''|'#'*) continue ;; esac
        key="${line%%=*}"; val="${line#*=}"
        key="$(printf '%s' "$key" | sed 's/^export[[:space:]]*//;s/[[:space:]]*$//')"
        case "$val" in \"*\") val="${val#\"}"; val="${val%\"}" ;; \'*\') val="${val#\'}"; val="${val%\'}" ;; esac
        case "$key" in
            WPORG_USER)     [ -n "${WPORG_USER:-}" ]     || WPORG_USER="$val" ;;
            WPORG_PASSWORD) [ -n "${WPORG_PASSWORD:-}" ] || WPORG_PASSWORD="$val" ;;
        esac
    done < "$ENV_FILE"
fi

# Ask a yes/no question; default is No. Reads from the terminal when there is one.
confirm() {
    local answer=''
    if [ -r /dev/tty ] && [ -t 0 ]; then
        read -r -p "$1 [y/N] " answer </dev/tty || answer=''
    else
        printf '%s [y/N] ' "$1"
        read -r answer || answer=''
        printf '\n'
    fi
    answer=$(printf '%s' "$answer" | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//')
    # Also accept Cyrillic "у"/"так" (typed with a Ukrainian keyboard layout).
    case "$answer" in
        y|Y|yes|YES|Yes|у|У|так|Так|ТАК) return 0 ;;
        *) return 1 ;;
    esac
}

# Undo everything this script changed in the working copy (used by --dry-run and on "no").
reset_wc() {
    (
        cd "$SVN_DIR"
        svn revert -R -q trunk assets >/dev/null 2>&1 || true
        tag_status=''
        if [ -n "${VERSION:-}" ]; then
            tag_status="$(svn status --depth empty "tags/$VERSION" 2>/dev/null || true)"
        fi
        if [ "${tag_status:0:1}" = 'A' ]; then
            svn revert -R -q "tags/$VERSION" >/dev/null 2>&1 || true
            rm -rf "tags/$VERSION"
        fi
        # Remove files that were copied in but never committed.
        svn status trunk assets 2>/dev/null | while IFS= read -r line; do
            case "$line" in
                '?'*) rm -rf "${line:8}" ;;
            esac
        done
        svn update -q trunk assets >/dev/null 2>&1 || true
    )
}

# First "<Name>: value" header line of a file (plugin header or readme), value only.
read_header() {
    { grep -m 1 -E "^[[:space:]*]*$1:" "$2" || true; } | sed -e "s/^[[:space:]*]*$1:[[:space:]]*//" -e 's/[[:space:]].*$//' | tr -d '\r'
}

# Build the WordPress.org package: wordpress-org-build/{trunk,assets,package/<slug>} and the zip.
# The project folder itself is never a build target.
build_package() {
    case "$STAGE_DIR" in
        "$BUILD_ROOT"/package/?*) ;;
        *) die "refusing to build: unexpected staging path: $STAGE_DIR" ;;
    esac
    rm -rf "$BUILD_TRUNK" "$BUILD_ASSETS" "$STAGE_ROOT"
    rm -f "$ZIP_PATH"
    mkdir -p "$STAGE_DIR/assets" "$STAGE_DIR/includes" "$STAGE_DIR/languages" "$BUILD_ASSETS"

    cp "$ROOT_DIR/$MAIN_FILE" "$ROOT_DIR/readme.txt" "$ROOT_DIR/uninstall.php" "$STAGE_DIR/"
    cp "$ROOT_DIR/assets/admin.css" "$ROOT_DIR/assets/admin.js" "$ROOT_DIR/assets/device.js" "$STAGE_DIR/assets/"
    cp "$ROOT_DIR/includes/"*.php "$STAGE_DIR/includes/"
    cp "$ROOT_DIR/languages/index.php" "$STAGE_DIR/languages/"

    # SVN trunk uses the same file set as the package.
    mkdir -p "$BUILD_TRUNK"
    cp -R "$STAGE_DIR/." "$BUILD_TRUNK/"

    # wordpress.org page assets (icons, banner) - not part of the plugin itself.
    cp "$ROOT_DIR/assets/icon-128x128.png" "$ROOT_DIR/assets/icon-256x256.png" \
       "$ROOT_DIR/assets/banner-772x250.png" "$BUILD_ASSETS/"

    ( cd "$STAGE_ROOT" && zip -rq "$ZIP_PATH" "$PLUGIN_SLUG" )
    cp "$ZIP_PATH" "$BUILD_ROOT/$PLUGIN_SLUG-$VERSION.zip"
}

# ---------------------------------------------------------------- tools
command -v zip >/dev/null 2>&1 || die "zip is not installed."
if [ "$BUILD_ONLY" -eq 0 ]; then
    command -v svn >/dev/null 2>&1 || die "svn is not installed. On macOS: brew install subversion"
    command -v rsync >/dev/null 2>&1 || die "rsync is not installed. On macOS: brew install rsync"
fi

# ---------------------------------------------------------------- version
VERSION="$(read_header 'Version' "$ROOT_DIR/$MAIN_FILE")"
STABLE_TAG="$(read_header 'Stable tag' "$ROOT_DIR/readme.txt")"
[ -n "$VERSION" ] || die "could not read 'Version:' from $MAIN_FILE"
[ -n "$STABLE_TAG" ] || die "could not read 'Stable tag:' from readme.txt"
[ "$VERSION" = "$STABLE_TAG" ] || die "version mismatch: $MAIN_FILE says $VERSION, readme.txt Stable tag says $STABLE_TAG"
case "$VERSION" in
    *[!0-9A-Za-z.-]*) die "unexpected version format: $VERSION" ;;
esac
ok "version $VERSION (plugin header and Stable tag match)"

if [ "$BUILD_ONLY" -eq 1 ]; then
    info "building the package"
    build_package
    ok "trunk:  $BUILD_TRUNK"
    ok "assets: $BUILD_ASSETS"
    ok "zip:    $BUILD_ROOT/$PLUGIN_SLUG-$VERSION.zip"
    exit 0
fi
[ "$DRY_RUN" -eq 1 ] && info "dry run: nothing will be committed"

info "checking that tags/$VERSION does not exist in $SVN_URL"
if svn ls "$SVN_URL/tags/$VERSION" >/dev/null 2>&1; then
    die "tags/$VERSION already exists in SVN. Bump the version in $MAIN_FILE and readme.txt first."
fi
svn ls "$SVN_URL" >/dev/null || die "cannot reach $SVN_URL"
ok "tags/$VERSION is free"

# ---------------------------------------------------------------- git
if command -v git >/dev/null 2>&1 && git -C "$ROOT_DIR" rev-parse --git-dir >/dev/null 2>&1; then
    BRANCH="$(git -C "$ROOT_DIR" rev-parse --abbrev-ref HEAD)"
    GIT_WARN=0
    if [ -n "$(git -C "$ROOT_DIR" status --porcelain)" ]; then
        warn "the git tree has uncommitted changes:"
        git -C "$ROOT_DIR" status --short >&2
        GIT_WARN=1
    fi
    if [ "$BRANCH" != "main" ]; then
        warn "you are on branch '$BRANCH', not main."
        GIT_WARN=1
    fi
    if [ "$GIT_WARN" -eq 1 ]; then
        confirm "Continue anyway?" || die "stopped."
    else
        ok "git: clean, on main ($(git -C "$ROOT_DIR" rev-parse --short HEAD))"
    fi
fi

# ---------------------------------------------------------------- build
info "building the package"
build_package
[ -f "$BUILD_TRUNK/$MAIN_FILE" ] || die "build did not produce $BUILD_TRUNK/$MAIN_FILE"
BUILT_VERSION="$(read_header 'Version' "$BUILD_TRUNK/$MAIN_FILE")"
[ "$BUILT_VERSION" = "$VERSION" ] || die "built trunk has version $BUILT_VERSION, expected $VERSION"

# ---------------------------------------------------------------- svn working copy
if [ -d "$SVN_DIR/.svn" ]; then
    WC_URL="$(svn info --show-item url "$SVN_DIR")"
    [ "$WC_URL" = "$SVN_URL" ] || die "$SVN_DIR is a checkout of $WC_URL, not $SVN_URL. Set SVN_DIR to another folder."
    if [ -n "$(svn status -q "$SVN_DIR")" ]; then
        warn "the SVN working copy has local changes (maybe from an interrupted run):"
        svn status -q "$SVN_DIR" >&2
        confirm "Discard them?" || die "stopped. Clean up $SVN_DIR first."
        reset_wc
    fi
    info "updating $SVN_DIR"
    svn update -q "$SVN_DIR"
elif [ -e "$SVN_DIR" ] && [ -n "$(ls -A "$SVN_DIR" 2>/dev/null)" ]; then
    die "$SVN_DIR exists, is not empty and is not an SVN working copy. Set SVN_DIR to another folder."
else
    info "first checkout into $SVN_DIR (tags are listed but not downloaded)"
    mkdir -p "$(dirname "$SVN_DIR")"
    svn checkout -q --depth immediates "$SVN_URL" "$SVN_DIR"
    svn update -q --set-depth infinity "$SVN_DIR/trunk" "$SVN_DIR/assets"
fi

cd "$SVN_DIR"
for dir in trunk assets tags; do
    [ -d "$dir" ] || die "the SVN repository has no /$dir folder"
done
[ ! -e "tags/$VERSION" ] || die "tags/$VERSION already exists in the working copy."

# ---------------------------------------------------------------- sync
info "syncing trunk"
rsync -a --delete --exclude '.svn' --exclude '.DS_Store' "$BUILD_TRUNK/" trunk/

if [ -d "$BUILD_ASSETS" ] && [ -n "$(ls -A "$BUILD_ASSETS" 2>/dev/null)" ]; then
    info "syncing wordpress.org assets"
    # No --delete here: screenshots or banners uploaded to SVN by hand are kept.
    rsync -a --exclude '.svn' --exclude '.DS_Store' "$BUILD_ASSETS/" assets/
    for extra in assets/*; do
        [ -f "$extra" ] || continue
        [ -e "$BUILD_ASSETS/${extra#assets/}" ] || warn "kept $extra (in SVN, not in the project)"
    done
else
    info "no wordpress.org assets in the build, skipping /assets"
fi

# ---------------------------------------------------------------- svn add / rm
ADDED=0
REMOVED=0
while IFS= read -r line; do
    path="${line:8}"
    case "$line" in
        '?'*) svn add -q --parents "$path"; ADDED=$((ADDED + 1)) ;;
        '!'*) svn rm -q "$path"; REMOVED=$((REMOVED + 1)) ;;
    esac
done < <(svn status trunk assets)

# Correct MIME types, so wordpress.org serves the images instead of downloading them.
while IFS= read -r -d '' file; do
    case "$file" in
        *.png|*.PNG) mime='image/png' ;;
        *.jpg|*.JPG|*.jpeg|*.JPEG) mime='image/jpeg' ;;
        *.gif|*.GIF) mime='image/gif' ;;
        *.svg|*.SVG) mime='image/svg+xml' ;;
        *) continue ;;
    esac
    if [ "$(svn propget svn:mime-type "$file" 2>/dev/null || true)" != "$mime" ]; then
        svn propset -q svn:mime-type "$mime" "$file"
    fi
done < <(find assets -path '*/.svn' -prune -o -type f -print0)

info "tagging: svn cp trunk tags/$VERSION"
svn cp -q trunk "tags/$VERSION"

# ---------------------------------------------------------------- review
STATUS="$(svn status trunk assets)"
count() { printf '%s\n' "$STATUS" | grep -cE "$1" || true; }
echo
info "changes to commit"
if [ -n "$STATUS" ]; then
    printf '%s\n' "$STATUS"
else
    printf '   (trunk and assets unchanged)\n'
fi
printf '   A  + tags/%s (copy of trunk)\n' "$VERSION"
echo
printf '   added: %s   modified: %s   deleted: %s   (svn add: %s, svn rm: %s)\n' \
    "$(count '^A')" "$(count '^(M|.M)')" "$(count '^D')" "$ADDED" "$REMOVED"
printf '   working copy: %s\n   repository:   %s\n' "$SVN_DIR" "$SVN_URL"
echo

if [ "$DRY_RUN" -eq 1 ]; then
    info "dry run: stopping before the commit, undoing local SVN changes"
    reset_wc
    ok "dry run finished. Run again without --dry-run to release $VERSION."
    exit 0
fi

if ! confirm "Commit 'Release $VERSION' to $SVN_URL?"; then
    reset_wc
    die "not committed. Local SVN changes were undone."
fi

USERNAME="${WPORG_USER:-}"
if [ -z "$USERNAME" ]; then
    if [ -t 0 ]; then
        read -r -p "WordPress.org username: " USERNAME </dev/tty
    else
        read -r USERNAME || true
    fi
fi
[ -n "$USERNAME" ] || die "no WordPress.org username given (set WPORG_USER)."

if [ -n "${WPORG_PASSWORD:-}" ]; then
    info "committing as $USERNAME (password from ${ENV_FILE##*/} / environment)"
    if ! printf '%s' "$WPORG_PASSWORD" | svn commit -m "Release $VERSION" \
            --username "$USERNAME" --password-from-stdin --non-interactive --no-auth-cache \
            trunk assets "tags/$VERSION"; then
        die "svn commit failed. If it is an authentication error, check WPORG_USER and WPORG_PASSWORD in $ENV_FILE (use the SVN password from wordpress.org Profile > Account & Security). Local changes are kept in $SVN_DIR; run the script again."
    fi
else
    info "committing as $USERNAME (svn will ask for the password if it needs it)"
    svn commit -m "Release $VERSION" --username "$USERNAME" trunk assets "tags/$VERSION"
fi
ok "released $VERSION: https://wordpress.org/plugins/$PLUGIN_SLUG/"
