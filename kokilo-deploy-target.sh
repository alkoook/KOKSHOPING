#!/usr/bin/env bash
set -Eeuo pipefail

if [[ $# != 4 ]]; then
    printf 'Usage: %s preflight|render-entry|verify-active branch1|branch2|master COMMIT /absolute/backup/manifest.json\n' "$0" >&2
    exit 2
fi

action="$1"
target="$2"
release_commit="$3"
backup_manifest="$4"

case "$target" in
    branch1) application='/home/u767871946/kokilo-app' ;;
    branch2) application='/home/u767871946/kokilo-branch2' ;;
    master) application='/home/u767871946/kokilo-master' ;;
    *) printf 'Unknown deployment target.\n' >&2; exit 2 ;;
esac

case "$action" in
    preflight|render-entry|verify-active) ;;
    *) printf 'Unknown deployment action.\n' >&2; exit 2 ;;
esac

[[ "$release_commit" =~ ^[a-f0-9]{40}$ && "$backup_manifest" == /* ]] || {
    printf 'An explicit commit and absolute backup manifest are required.\n' >&2
    exit 2
}

[[ -d "$application/.git" && -f "$application/vendor/autoload.php" ]] || {
    printf 'Selected application checkout or production dependencies are missing.\n' >&2
    exit 1
}

[[ "$(cd "$application" && pwd -P)" == "$application" ]] || {
    printf 'Selected application path is linked or redirected.\n' >&2
    exit 1
}

[[ -d "$application/storage/app" && ! -L "$application/storage" && ! -L "$application/storage/app" && "$(cd "$application/storage/app" && pwd -P)" == "$application/storage/app" ]] || {
    printf 'Selected storage path is missing or redirected.\n' >&2
    exit 1
}

command -v flock >/dev/null || {
    printf 'A deployment lock utility is required.\n' >&2
    exit 1
}
exec 9>"$application/storage/app/.kokilo-deployment.lock"
flock -n 9 || {
    printf 'This installation already has an active deployment check.\n' >&2
    exit 1
}

[[ "$(git -C "$application" rev-parse --show-toplevel)" == "$application" ]] || {
    printf 'Git checkout does not match the selected application.\n' >&2
    exit 1
}

[[ -z "$(git -C "$application" status --porcelain --untracked-files=normal)" ]] || {
    printf 'Git working tree is not clean.\n' >&2
    exit 1
}

[[ "$(git -C "$application" rev-parse HEAD)" == "$release_commit" ]] || {
    printf 'Installed checkout does not match the explicit release commit.\n' >&2
    exit 1
}

[[ -x /usr/bin/php && -x /usr/local/bin/composer ]] || {
    printf 'Verified Hostinger PHP and Composer executables are unavailable.\n' >&2
    exit 1
}

"/usr/bin/php" -r 'exit(PHP_VERSION_ID >= 80500 ? 0 : 1);' || {
    printf 'PHP 8.5 or later is required.\n' >&2
    exit 1
}

(cd "$application" && /usr/local/bin/composer check-platform-reqs --no-dev >/dev/null)

case "$action" in
    render-entry) (cd "$application" && /usr/bin/php kokilo-deployment.php render-entry "$target" "$release_commit" "$backup_manifest") ;;
    verify-active) (cd "$application" && /usr/bin/php kokilo-deployment.php check-active "$target" "$release_commit" "$backup_manifest") ;;
    preflight) (cd "$application" && /usr/bin/php kokilo-deployment.php check "$target" "$release_commit" "$backup_manifest") ;;
esac
