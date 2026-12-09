FROM php:8.3-fpm-alpine

RUN apk add --no-cache \
        sqlite-dev \
        libcurl \
        curl-dev \
        oniguruma-dev \
        sqlite \
    && docker-php-ext-install pdo pdo_sqlite curl mbstring \
    && rm -rf /var/cache/apk/*

WORKDIR /app

COPY . /app

RUN mkdir -p var/logs \
    && chown -R www-data:www-data var

USER www-data

EXPOSE 9000
