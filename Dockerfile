# syntax=docker/dockerfile:1

FROM node:22-bookworm-slim AS frontend-build

WORKDIR /opt/bocs-ui

COPY --from=bocs_frontend package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY --from=bocs_frontend babel.config.js vue.config.js ./
COPY --from=bocs_frontend public ./public
COPY --from=bocs_frontend src ./src

ARG VUE_APP_API_BASE_URL=/api
ARG VUE_APP_URL=/BOCS

RUN VUE_APP_API_BASE_URL="$VUE_APP_API_BASE_URL" \
    VUE_APP_URL="$VUE_APP_URL" \
    npm run build

FROM php:8.5-apache

WORKDIR /var/www/html/bocs2026

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd mbstring pdo_mysql zip \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/local.ini /usr/local/etc/php/conf.d/local.ini
COPY docker/apache2/sites-available/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY . .

RUN composer install --prefer-dist --no-interaction --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache

# Keep compiled frontend assets outside the API's development bind mount.
COPY --from=frontend-build /opt/bocs-ui/dist /var/www/bocs-ui

EXPOSE 80

CMD ["apache2-foreground"]
