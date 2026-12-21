FROM php:8.6-cli-alpine

RUN apk add --no-cache \
    git \
    unzip \
    sqlite-dev \
    postgresql-dev \
    oniguruma-dev \
    && docker-php-ext-install \
    pdo \
    pdo_sqlite \
    pdo_pgsql \
    mbstring

RUN git config --global --add safe.directory /app

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
