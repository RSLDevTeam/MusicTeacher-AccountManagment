#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

if [ -z "${DOCKER_SSH_AUTH_SOCK:-}" ]; then
    case "$(uname -s)" in
        Darwin) DOCKER_SSH_AUTH_SOCK=/run/host-services/ssh-auth.sock ;;
        *)
            if [ -z "${SSH_AUTH_SOCK:-}" ] || [ ! -S "$SSH_AUTH_SOCK" ]; then
                echo 'Start an SSH agent and load a key with access to the private Cognito repository.' >&2
                echo 'On Windows, run this script inside Ubuntu on WSL 2 with Docker Desktop integration enabled.' >&2
                exit 1
            fi
            DOCKER_SSH_AUTH_SOCK=$SSH_AUTH_SOCK
            ;;
    esac
fi
export DOCKER_SSH_AUTH_SOCK

docker compose -f compose.yaml -f docker/compose.ssh.yaml run --rm --no-deps -T app \
    sh -c 'ssh-add -l >/dev/null || { echo "No SSH keys available. Load an authorized key into your host SSH agent." >&2; exit 1; }; exec composer "$@"' sh "$@"
