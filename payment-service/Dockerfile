FROM php:8.4-cli-alpine

RUN apk add --no-cache postgresql-dev \
    && docker-php-ext-install pdo_pgsql

WORKDIR /srv
COPY . .

# Servidor embutido do PHP com vários workers (suficiente para o serviço de demo).
ENV PHP_CLI_SERVER_WORKERS=8
EXPOSE 8080
CMD ["sh", "-c", "php bin/migrate.php && exec php -S 0.0.0.0:8080 -t public public/index.php"]
