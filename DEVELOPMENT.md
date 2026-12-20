# MusicTeacher development

The development environment runs entirely in Docker Compose. Only Docker Desktop
is needed on the host; PHP, Composer, Node, npm, MySQL, and phpMyAdmin run in
containers.

## First setup

```sh
sh docker/setup.sh
```

This builds the development image, installs dependencies, prepares `.env`,
generates the application key, starts MySQL, runs migrations, builds frontend
assets, and starts the services.

Setup downloads the Cognito package over HTTPS. Once its GitHub repository is
public, setup needs no SSH key or GitHub credentials for the package.

### Windows (WSL 2)

Install Docker Desktop with the WSL 2 backend and enable integration for your
Ubuntu distribution. Use Linux containers. Clone the repository inside Ubuntu's
Linux filesystem, such as `~/projects/musicteacher`, rather than under `/mnt/c`.
Run setup and daily Docker commands in the Ubuntu terminal. No PHP, Composer,
Node, npm, or database installation is needed on Windows or in Ubuntu.

Run setup from the Ubuntu terminal:

```sh
sh docker/setup.sh
```

Use Ubuntu with WSL 2 to run the setup script on Windows. macOS uses the same
setup command.

To verify on a Windows machine after setup:

```sh
docker compose ps -a
docker compose exec -T app sh docker/test-composer.sh
docker compose exec app php artisan test --compact
docker compose logs --tail=30 queue
```

Check that all five services remain running, `app` and `mysql` are healthy, and
the application opens in the Windows browser. Edit a frontend file and check
that Vite updates the page. These steps exercise Windows/WSL file sharing and
networking; running Linux containers on a Mac alone cannot verify those layers.

## Daily use

```sh
docker compose up -d
docker compose logs -f app queue vite
docker compose stop
```

The queue uses a worker with a 60-second job timeout, below the database queue's
default 90-second retry window. Docker restarts the worker after an unexpected
exit. A deliberate `docker compose stop` keeps it stopped. If you customize
`DB_QUEUE_RETRY_AFTER`, keep it several seconds above the worker timeout.
After changing PHP code or queue configuration, reload the worker with
`docker compose restart queue`. Docker allows 70 seconds for a graceful stop.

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
sh docker/composer.sh require vendor/package
sh docker/composer.sh install
docker compose exec app npm install package-name
docker compose exec app npm run build
docker compose exec app npm run types:check
docker compose exec app vendor/bin/pint --dirty
```

Laravel Boost is installed as a development dependency. Run its MCP server with:

```sh
docker compose exec -T app php artisan boost:mcp
```

## API authentication

The API uses a separate account table on the application's default database
connection. The Docker defaults in `.env.example` point to the Compose MySQL
service. Set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
`DB_USERNAME`, and `DB_PASSWORD` to the values for your environment. Keep
`CACHE_STORE=database` so JWT revocations persist across requests and instances.
The migrations also create `personal_access_tokens` for Guestlist schema parity.

After installing dependencies for a fresh environment, generate a local signing
secret and run the migrations. Generating a replacement secret invalidates
previously issued tokens.

```sh
docker compose exec app php artisan jwt:secret --force --quiet
docker compose exec app php artisan migrate
docker compose exec app php artisan route:list --path=api -v
```

Set a different `JWT_SECRET` in each deployment environment and use the same
secret across instances of that environment. The defaults are `JWT_TTL=2880`
minutes, `JWT_ALGO=HS256`, `JWT_BLACKLIST_ENABLED=true`, and
`JWT_BLACKLIST_GRACE_PERIOD=0`.

Registration and login are public. Every API account has access to the same
protected routes. `GET /api/me` returns the account associated with the bearer
token, and `POST /api/logout` immediately revokes that token. Web sign-in
continues to use Cognito.

```sh
api_base='http://localhost:8000/api'
credentials='{"email":"integration@example.test","password":"replace-this-password"}'

curl --json "$credentials" "$api_base/register"
curl --json "$credentials" "$api_base/login"

# Copy access_token from the login response.
api_token='<access_token>'
curl -H 'Accept: application/json' -H "Authorization: Bearer $api_token" "$api_base/me"
curl -X POST -H 'Accept: application/json' -H "Authorization: Bearer $api_token" "$api_base/logout"
```

## Cognito package

Repository: [RSLDevTeam/Laravel-Cognito-Integration](https://github.com/RSLDevTeam/Laravel-Cognito-Integration)

Environment variables: [.env.example (v0.2.0-rc.8)](https://github.com/RSLDevTeam/Laravel-Cognito-Integration/blob/v0.2.0-rc.8/.env.example)

Composer downloads the version pinned in `composer.lock` as a ZIP over HTTPS.
To reinstall project dependencies inside Docker after the repository is public:

```sh
sh docker/composer.sh install
```

The Cognito variables from the package's linked example are included in this
project's `.env.example`, with empty credential placeholders and callback URLs
based on `APP_URL`. Supply actual values in the local `.env` or deployment
environment. Local HTTP is enabled for localhost development; use HTTPS callback
and logout URLs and `COGNITO_ALLOW_LOCAL_HTTP=false` in production.

Private pages require the Cognito session proof created by the package callback.
The application applies Cognito middleware explicitly to its private routes and
owns its identity-table migration. Package-wide web protection and automatic
package migrations are disabled in `config/cognito.php` to preserve these choices.
The application's resolver and access policy still require verified email and
never link accounts by email alone. `config/cognito.php` contains the release's
new settings. Optional migration, outbound sync, role mapping and password tools
remain disabled. New secret placeholders are blank. First-login redirects and
blocked roles can be configured through their corresponding environment values.

`COGNITO_BROKER_COMPATIBILITY=true` uses the RSL broker flow with session-bound
state and requires a confidential app client with `COGNITO_CLIENT_SECRET`.
This mode omits nonce and PKCE parameters. For direct Cognito, set it to `false`
to use nonce validation and S256 PKCE.

## Next.js signed-in Home

Set `MUSICTEACHER_HOME_URL=http://localhost:3000/rsl-awards/` in the local Laravel
`.env`. Keep the existing local Cognito callback on port 8000. Start both
apps and open `http://localhost:3000/rsl-awards/`. Use `localhost` consistently in
the browser so the same development session cookie reaches both ports.

The Next.js server needs `MUSICTEACHER_LARAVEL_ORIGIN=http://localhost:8000`,
`MUSICTEACHER_AUTH_ORIGIN=http://localhost:8000` and
`MUSICTEACHER_SESSION_COOKIE` set to Laravel's configured session cookie
name (see `SESSION_COOKIE` in `config/session.php`). The signed-in Home
links teachers to `/rsl-awards/teacher-profile/` and administrators to
`/rsl-awards/profile-reviews/`. Both screens call Laravel server-side.

For hosted environments, set `MUSICTEACHER_HOME_URL` to the HTTPS frontend
URL ending in `/rsl-awards/`. Route the browser's `/auth/musicteacher`,
`/auth/musicteacher/logout`, `/cognito/login`, `/cognito/callback` and
`/cognito/signed-out` paths on that frontend host to Laravel. Register the
exact HTTPS callback and sign-out URLs with the environment's Cognito
client. Preserve Laravel's session cookies and OAuth redirects on these
paths and bypass caching. Use a host-only, secure, HttpOnly session cookie,
keep `MUSICTEACHER_AUTH_ORIGIN` unset for same-origin browser sign-in, and
configure the Laravel upstream and cookie name as server-only Worker
settings. The Next.js server reads `GET /api/v1/home` directly from that
upstream. Direct Laravel sign-in retains its existing destinations.

### Pilot import for existing teachers

After migrating the local database, put a reviewed JSON list of eligible
WordPress profiles in Laravel's ignored `storage/app/private` directory.
Use the legacy WordPress ID and published slug. Laravel generates a fresh
profile GUID on first import and retains it on repeat imports.
Use the pilot user's verified staging Cognito email for local testing.

```json
[
  {
    "wordpress_user_id": 312,
    "email": "teacher@example.test",
    "slug": "example-teacher"
  }
]
```

```sh
docker compose exec -T app php artisan migrate
docker compose exec -T app php artisan musicteacher:import-teacher-profiles storage/app/private/pilot-teachers.json
```

On the next successful Cognito sign-in, Laravel links the matching profile
to the authenticated account. The link is retained when the sign-in email
changes. Importing the same file again leaves existing links and records
in place. Conflicting rows reject the batch. Until the public projection
carries the new Laravel GUID, Home resolves the legacy profile by requiring
both its WordPress ID and slug to match the existing D1 row.

## Development tools

The Laravel installer and Laravel Cloud CLI are installed inside the development
image. To access them, use `docker compose exec app laravel` or
`docker compose exec app cloud`. Cloud authentication and deployment are separate
from local development.

Use `APP_PORT`, `VITE_PORT`, and `PHPMYADMIN_PORT` in `.env` to change host ports.
If the application port changes, update `APP_URL` too. Rebuild after changes to
`docker/Dockerfile` with `docker compose build app` and restart services using
`docker compose up -d`.

### Teacher profile photos

The local pilot stores photos on Laravel's private disk. The website loads them
through authenticated Laravel routes. MySQL stores the photo key in the draft
and submitted review snapshot. A replacement gets a new key, so a pending review
still shows the photo that was submitted.

For a local migration, fetch a member by WordPress user ID from the same
BuddyBoss members endpoint used by the website sync. Check that the returned
ID matches and that the current portrait belongs to that user. Keep the source
bundle under ignored `storage/app/private`. Save the original bytes as
`<wordpress_user_id>.image` and list each result in `manifest.json`, for example
`[{"wordpress_user_id":128,"status":"exported"}]`. Use `no_owned_avatar` for a
missing or default photo and `source_unavailable` when a photo cannot be read.

```sh
docker compose exec -T app php artisan musicteacher:import-teacher-photos storage/app/private/teacher-photos --dry-run
docker compose exec -T app php artisan musicteacher:import-teacher-photos storage/app/private/teacher-photos
```

The local importer preserves existing draft photos and submitted reviews on
reruns. Hosted storage and bulk migration are deferred.
