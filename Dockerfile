FROM composer:2 AS composer-bin

FROM php:8.3-fpm-alpine

RUN apk add --no-cache icu-libs libzip     && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev     && docker-php-ext-install -j"$(nproc)" bcmath intl opcache pdo_mysql zip     && apk del .build-deps

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json ./
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts

COPY . .

RUN composer dump-autoload --optimize     && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache     && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 9000

CMD ["php-fpm"]
