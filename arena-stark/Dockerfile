FROM php:8.4-fpm-alpine

# Dependências de sistema (nodejs/npm: o plugin Wayfinder do Vite precisa do
# PHP para gerar as rotas tipadas, então o build do front roda neste container)
RUN apk add --no-cache \
    git curl zip unzip shadow \
    libpng-dev libjpeg-turbo-dev libwebp-dev libzip-dev \
    oniguruma-dev icu-dev linux-headers \
    nodejs npm

RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_mysql mbstring zip gd bcmath intl pcntl opcache

RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && pecl install redis && docker-php-ext-enable redis \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# O código é montado como volume no Compose. Alinhamos o UID do www-data com o
# do usuário do host para que storage/ e vendor/ continuem editáveis nos dois lados.
ARG UID=1000
RUN usermod -u ${UID} www-data && groupmod -g ${UID} www-data

WORKDIR /var/www

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --optimize \
    && chown -R www-data:www-data /var/www

COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-arena.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-arena.ini
COPY docker/entrypoint.sh /usr/local/bin/arena-entrypoint
RUN chmod +x /usr/local/bin/arena-entrypoint

EXPOSE 9000
ENTRYPOINT ["arena-entrypoint"]
CMD ["php-fpm"]
