FROM php:8.4-cli

RUN apt-get update && apt-get install -y \
    git unzip mariadb-client libzip-dev libpng-dev libjpeg-dev libwebp-dev libonig-dev libxml2-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql zip gd exif intl bcmath \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php/php-dev.ini /usr/local/etc/php/conf.d/99-gestion-stock.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
