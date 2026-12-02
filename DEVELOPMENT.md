# MusicTeacher development

The development environment runs entirely in Docker Compose. Only Docker Desktop
is needed on the host; PHP, Composer, Node, npm, MySQL, and phpMyAdmin run in
containers.

## First setup

```sh
./docker/setup.sh
```

This builds the development image, installs dependencies, prepares `.env`,
generates the application key, starts MySQL, runs migrations, builds frontend
assets, and starts the services.

## Daily use

```sh
docker compose up -d
docker compose logs -f app queue vite
docker compose stop
```

- Application: http://localhost:8000
- phpMyAdmin: http://localhost:8080
- Vite serves frontend changes on port 5173 automatically.

Sign in with an RSL account through Cognito. A local application account is
created after the first successful sign-in with a verified email address.
Local password login, registration, password reset and passkey login are disabled.

phpMyAdmin connects to the `mysql` service. The default local database is
`musicteacher`, username `musicteacher`, and password `localpassword`. Database
settings are in `.env`; `.env.example` contains the development defaults.

MySQL data lives in the `musicteacher_mysql-data` Docker volume and survives
container restarts and `docker compose down`. Removing that volume deletes the
database. MySQL is accessible within the Compose network, with no host database
port required.

## Common commands

```sh
docker compose exec app php artisan migrate
docker compose exec app php artisan test
docker compose exec app composer require vendor/package
docker compose exec app composer install
docker compose exec app npm install package-name
docker compose exec app npm run build
docker compose exec app npm run types:check
docker compose exec app vendor/bin/pint --dirty
```

Laravel Boost is installed as a development dependency. Run its MCP server with:

```sh
docker compose exec -T app php artisan boost:mcp
```

## Cognito package

Repository: [RSLDevTeam/Laravel-Cognito-Integration](https://github.com/RSLDevTeam/Laravel-Cognito-Integration)

Environment variables: [.env.example (v0.1.0)](https://github.com/RSLDevTeam/Laravel-Cognito-Integration/blob/v0.1.0/.env.example)

The installing account or SSH key needs access to the repository. The development
image includes an SSH client and GitHub's published Ed25519 host key. The app
container forwards Docker Desktop's host SSH agent; private keys stay on the host.
Load an authorized key into your host agent before installing (for example,
`ssh-add --apple-use-keychain ~/.ssh/id_ed25519` on macOS).

Rebuild and restart after updating the image or forwarding configuration:

```sh
docker compose build app
docker compose up -d
docker compose exec app ssh-add -l
```

For Docker Engine on Linux, set `DOCKER_SSH_AUTH_SOCK` to your host's
`SSH_AUTH_SOCK` path before starting Compose. Docker Desktop uses
`/run/host-services/ssh-auth.sock` by default. Only the app service receives
the forwarded agent.

Run the installation inside Docker:

```sh
docker compose exec app composer config repositories.cognito vcs 'git@github.com:RSLDevTeam/Laravel-Cognito-Integration.git'
docker compose exec app composer config preferred-install.rsl/laravel-cognito source
docker compose exec app composer require 'rsl/laravel-cognito:^0.1'
```

Composer installs this private package from source using SSH; other packages use
distribution archives. This avoids requiring a separate GitHub API token for
the private archive download.

The Cognito variables from the package's linked example are included in this
project's `.env.example`, with empty credential placeholders and callback URLs
based on `APP_URL`. Supply actual values in the local `.env` or deployment
environment. Local HTTP is enabled for localhost development; use HTTPS callback
and logout URLs and `COGNITO_ALLOW_LOCAL_HTTP=false` in production.

## Development tools

The Laravel installer and Laravel Cloud CLI are installed inside the development
image. To access them, use `docker compose exec app laravel` or
`docker compose exec app cloud`. Cloud authentication and deployment are separate
from local development.

Use `APP_PORT`, `VITE_PORT`, and `PHPMYADMIN_PORT` in `.env` to change host ports.
If the application port changes, update `APP_URL` too. Rebuild after changes to
`docker/Dockerfile` with `docker compose build app` and restart services using
`docker compose up -d`.
