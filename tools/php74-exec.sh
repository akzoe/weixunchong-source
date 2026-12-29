#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${WXC_PHP74_CI_IMAGE:-weixunchong/php74-ci:7.4.33-v1}"
case "${APP_CONFIG_PATH:-}" in
    ''|/*) ;;
    *) export APP_CONFIG_PATH="$PWD/$APP_CONFIG_PATH" ;;
esac
cd "$ROOT"

resolve_local_php74() {
    local candidate="${WXC_PHP74_BIN:-}"
    if [ -n "$candidate" ] && [ -x "$candidate" ] \
        && "$candidate" -r 'exit(PHP_VERSION === "7.4.33" ? 0 : 1);' 2>/dev/null; then
        printf '%s\n' "$candidate"
        return 0
    fi
    if command -v php >/dev/null 2>&1 \
        && php -r 'exit(PHP_VERSION === "7.4.33" ? 0 : 1);' 2>/dev/null; then
        command -v php
        return 0
    fi
    return 1
}

if local_php="$(resolve_local_php74)"; then
    cd "$ROOT"
    exec "$local_php" "$@"
fi

command -v docker >/dev/null 2>&1 || {
    echo "php74-exec: need PHP 7.4.33 locally (set WXC_PHP74_BIN) or Docker" >&2
    exit 1
}
docker info >/dev/null 2>&1 || {
    echo "php74-exec: Docker daemon is not available" >&2
    exit 1
}

docker build --tag "$IMAGE" "$ROOT/tools/docker/php74" >&2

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
            echo "php74-exec: linked worktree git metadata is outside its common directory" >&2
            exit 1
            ;;
    esac
fi

CONFIG_ARGS=()
config_path="${APP_CONFIG_PATH:-}"
if [ -n "$config_path" ] && [ -f "$config_path" ] && command -v php >/dev/null 2>&1 \
    && config_path="$(php -r '
        $path = realpath($argv[1]);
        $config = $path === false ? null : include $path;
        if (!is_array($config) || !preg_match("/_test$/", (string) ($config["DB_NAME"] ?? "")) || ($config["ENV"] ?? "") !== "testing") {
            exit(1);
        }
        echo $path;
    ' -- "$config_path" 2>/dev/null)" && [ -n "$config_path" ]; then
    case "$config_path" in
        "$ROOT"/*) CONFIG_ARGS+=(--env "APP_CONFIG_PATH=/workspace/${config_path#"$ROOT"/}") ;;
        *) CONFIG_ARGS+=(--env APP_CONFIG_PATH=/workspace/.env.php.test --volume "$config_path:/workspace/.env.php.test:ro") ;;
    esac
fi

docker run --rm \
    --user "$(id -u):$(id -g)" \
    --env HOME=/tmp/home \
    --env PATH="/opt/wxc-bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" \
    --env DB_HOST="${WXC_PHP74_DOCKER_DB_HOST:-host.docker.internal}" \
    --env WXC_REQUIRE_INTEGRATION_DB \
    --env CI \
    --env WXC_SKIP_HOST_JS_VM \
    --add-host=host.docker.internal:host-gateway \
    --volume "$ROOT:/workspace" \
    --volume "$ROOT/tools/php74-bin:/opt/wxc-bin:ro" \
    ${GIT_MOUNTS[@]+"${GIT_MOUNTS[@]}"} \
    ${CONFIG_ARGS[@]+"${CONFIG_ARGS[@]}"} \
    --workdir /workspace \
    "$IMAGE" \
    sh -ec 'mkdir -p "$HOME"; git config --global --add safe.directory /workspace; exec php "$@"' php "$@"
