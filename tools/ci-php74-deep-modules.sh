#!/usr/bin/env bash
# Run the architecture gate on the exact production PHP runtime.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
IMAGE="${WXC_PHP74_CI_IMAGE:-weixunchong/php74-ci:7.4.33-v1}"

command -v docker >/dev/null 2>&1 || {
    echo "ci-php74-deep-modules: Docker is required" >&2
    exit 1
}
docker info >/dev/null 2>&1 || {
    echo "ci-php74-deep-modules: Docker daemon is not available" >&2
    exit 1
}
[ -f "$ROOT/composer.phar" ] || {
    echo "ci-php74-deep-modules: composer.phar is required" >&2
    exit 1
}
[ -f "$ROOT/vendor/autoload.php" ] || {
    echo "ci-php74-deep-modules: root development dependencies are required" >&2
    exit 1
}

echo "ci-php74-deep-modules: building pinned PHP 7.4.33 verifier"
docker build --tag "$IMAGE" "$ROOT/tools/docker/php74"

# Linked worktree .git files point outside the checkout. Give Git a read-only
# view of its common store so the architecture gate can run inside the container.
GIT_MOUNTS=()
git_file=''
trap 'if [ -n "$git_file" ]; then rm -f -- "$git_file"; fi' EXIT
if [ -f "$ROOT/.git" ]; then
    git_dir="$(git -C "$ROOT" rev-parse --absolute-git-dir)"
    common_dir="$(git -C "$ROOT" rev-parse --path-format=absolute --git-common-dir)"
    case "$git_dir" in
        "$common_dir"/*)
            git_file="$(mktemp "${TMPDIR:-/tmp}/wxc-php74-gitfile.XXXXXX")"
            printf 'gitdir: /opt/wxc-git/%s\n' "${git_dir#"$common_dir"/}" > "$git_file"
            GIT_MOUNTS=(
                --volume "$common_dir:/opt/wxc-git:ro"
                --volume "$git_file:/workspace/.git:ro"
            )
            ;;
        *)
            echo "ci-php74-deep-modules: linked worktree git metadata is outside its common directory" >&2
            exit 1
            ;;
    esac
fi

echo "ci-php74-deep-modules: running architecture gate"
docker run --rm \
    --user "$(id -u):$(id -g)" \
    --network none \
    --env HOME=/tmp/home \
    --env COMPOSER_HOME=/tmp/composer \
    --env COMPOSER_CACHE_DIR=/tmp/composer-cache \
    --volume "$ROOT:/workspace" \
    ${GIT_MOUNTS[@]+"${GIT_MOUNTS[@]}"} \
    --workdir /workspace \
    "$IMAGE" \
    bash -euo pipefail -c '
        mkdir -p "$HOME"
        git config --global --add safe.directory /workspace
        test "$(php -r "echo PHP_VERSION;")" = "7.4.33"
        php composer.phar deep-modules
    '

echo "ci-php74-deep-modules: PHP 7.4.33 architecture gate passed"
