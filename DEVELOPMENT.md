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

The React starter kit includes registration and login. Create an application
account through the registration page.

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

The Laravel installer and Laravel Cloud CLI are installed inside the development
image. To access them, use `docker compose exec app laravel` or
`docker compose exec app cloud`. Cloud authentication and deployment are separate
from local development.

Use `APP_PORT`, `VITE_PORT`, and `PHPMYADMIN_PORT` in `.env` to change host ports.
If the application port changes, update `APP_URL` too. Rebuild after changes to
`docker/Dockerfile` with `docker compose build app` and restart services using
`docker compose up -d`.
