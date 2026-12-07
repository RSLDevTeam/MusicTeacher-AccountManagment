#!/bin/sh
set -eu

project_dir=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
test_dir=$(mktemp -d)
trap 'rm -rf "$test_dir"' EXIT HUP INT TERM
mkdir -p "$test_dir/project/docker" "$test_dir/bin"
cp "$project_dir/docker/composer.sh" "$test_dir/project/docker/composer.sh"

cat > "$test_dir/bin/uname" <<'SH'
#!/bin/sh
printf '%s\n' "$TEST_PLATFORM"
SH
cat > "$test_dir/bin/docker" <<'SH'
#!/bin/sh
printf '%s\n' "$DOCKER_SSH_AUTH_SOCK" "$@" > "$TEST_DOCKER_CALL"
exit "${TEST_DOCKER_EXIT:-0}"
SH
chmod +x "$test_dir/bin/uname" "$test_dir/bin/docker"
export PATH="$test_dir/bin:$PATH"
export TEST_DOCKER_CALL="$test_dir/call"
unset DOCKER_SSH_AUTH_SOCK SSH_AUTH_SOCK

TEST_PLATFORM=Darwin sh "$test_dir/project/docker/composer.sh" require 'example/package:^1.0'
grep -Fx '/run/host-services/ssh-auth.sock' "$TEST_DOCKER_CALL" >/dev/null
grep -Fx 'docker/compose.ssh.yaml' "$TEST_DOCKER_CALL" >/dev/null
grep -Fx 'example/package:^1.0' "$TEST_DOCKER_CALL" >/dev/null
echo 'PASS: Mac forwarding and Composer arguments'

rm "$TEST_DOCKER_CALL"
if TEST_PLATFORM=Linux sh "$test_dir/project/docker/composer.sh" install > "$test_dir/error" 2>&1; then
    echo 'FAIL: Linux without an SSH agent should stop before invoking Docker' >&2
    exit 1
fi
test ! -e "$TEST_DOCKER_CALL"
grep -F 'WSL 2' "$test_dir/error" >/dev/null
echo 'PASS: Linux/WSL missing agent reports setup instructions'

# A Unix socket exercises the Linux/WSL agent detection path.
php -r '$socket = stream_socket_server("unix://".$argv[1]); if ($socket === false) { exit(1); }' "$test_dir/agent.sock"
TEST_PLATFORM=Linux SSH_AUTH_SOCK="$test_dir/agent.sock" sh "$test_dir/project/docker/composer.sh" install
grep -Fx "$test_dir/agent.sock" "$TEST_DOCKER_CALL" >/dev/null
echo 'PASS: Linux/WSL socket selection'

TEST_PLATFORM=Linux DOCKER_SSH_AUTH_SOCK="$test_dir/custom agent.sock" sh "$test_dir/project/docker/composer.sh" install
grep -Fx "$test_dir/custom agent.sock" "$TEST_DOCKER_CALL" >/dev/null
echo 'PASS: explicit socket override preserves spaces'

exit_code=0
TEST_PLATFORM=Darwin TEST_DOCKER_EXIT=23 sh "$test_dir/project/docker/composer.sh" install || exit_code=$?
test "$exit_code" -eq 23
echo 'PASS: installation errors propagate to setup'
