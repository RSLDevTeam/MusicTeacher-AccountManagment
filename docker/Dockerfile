FROM node:22-bookworm-slim AS node
FROM php:8.5-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    git openssh-client unzip libzip-dev libicu-dev libonig-dev \
    && docker-php-ext-install -j$(nproc) pdo_mysql mbstring intl zip bcmath pcntl \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

RUN printf '%s\n' 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl' > /etc/ssh/ssh_known_hosts

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/root/.composer/vendor/bin:${PATH}"
RUN composer global require laravel/installer laravel/cloud-cli --no-interaction --prefer-dist
WORKDIR /var/www/html
EXPOSE 8000 5173
