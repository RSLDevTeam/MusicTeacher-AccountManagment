#!/bin/sh
set -eu

project_dir=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
test_dir=$(mktemp -d)
trap 'rm -rf "$test_dir"' EXIT HUP INT TERM
mkdir -p "$test_dir/project/docker" "$test_dir/bin"
cp "$project_dir/docker/composer.sh" "$test_dir/project/docker/composer.sh"

cat > "$test_dir/bin/docker" <<'SH'
#!/bin/sh
printf '%s\n' "$PWD" "$@" > "$TEST_DOCKER_CALL"
exit "${TEST_DOCKER_EXIT:-0}"
SH
chmod +x "$test_dir/bin/docker"
export PATH="$test_dir/bin:$PATH"
export TEST_DOCKER_CALL="$test_dir/call"
unset DOCKER_SSH_AUTH_SOCK SSH_AUTH_SOCK

sh "$test_dir/project/docker/composer.sh" install --no-interaction --prefer-dist
printf '%s\n' "$(cd "$test_dir/project" && pwd -P)" \
    compose run --rm --no-deps -T app composer install --no-interaction --prefer-dist > "$test_dir/expected"
diff -u "$test_dir/expected" "$TEST_DOCKER_CALL"
echo 'PASS: install runs in Docker from the project directory without an SSH agent'

exit_code=0
TEST_DOCKER_EXIT=23 sh "$test_dir/project/docker/composer.sh" install || exit_code=$?
test "$exit_code" -eq 23
echo 'PASS: installation errors propagate to setup'
