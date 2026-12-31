FROM node:22-alpine AS frontend
WORKDIR /src
COPY package.json package-lock.json vite.config.js ./
COPY resources ./resources
RUN npm ci --no-audit --no-fund && npm run build

FROM php:8.4-fpm-alpine AS app
RUN apk add --no-cache bash curl icu-dev libzip-dev oniguruma-dev linux-headers freetype-dev libjpeg-turbo-dev libpng-dev $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install bcmath gd intl mbstring opcache pdo_mysql pcntl zip \
    && pecl install redis \
    && docker-php-ext-enable redis opcache \
    && apk del $PHPIZE_DEPS
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
COPY public ./public
COPY resources ./resources
COPY routes ./routes
COPY artisan ./.env.example ./
COPY docker/entrypoint.sh /usr/local/bin/schoolyar-entrypoint
# The Laravel app consumes Compose-provided secrets and DB settings at runtime.
# Make those trusted container environment variables available to PHP-FPM workers.
RUN chmod 0755 /usr/local/bin/schoolyar-entrypoint \
    && printf '\nclear_env = no\n' >> /usr/local/etc/php-fpm.d/www.conf
COPY --from=frontend /src/public/build ./public/build
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader --classmap-authoritative \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache storage/app/private public/fonts/custom \
    && chown -R www-data:www-data storage bootstrap/cache public/fonts/custom
USER www-data
ENTRYPOINT ["/usr/local/bin/schoolyar-entrypoint"]
CMD ["php-fpm", "-F"]
