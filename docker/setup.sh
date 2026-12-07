#!/bin/sh
set -eu
cd "$(dirname "$0")/.."

docker compose build app
if [ ! -f .env ]; then
    cp .env.example .env
fi
sh docker/composer.sh install --no-interaction --prefer-dist
docker compose run --rm --no-deps app npm ci
if ! grep -q '^APP_KEY=base64:' .env; then
    docker compose run --rm --no-deps app php artisan key:generate --no-interaction
fi
docker compose up -d --wait mysql
docker compose run --rm app php artisan migrate --force --no-interaction
docker compose run --rm --no-deps app npm run build
docker compose up -d --wait
