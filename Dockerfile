# Laboratoire PHP 8.6 / Apache pour le cours "Transaction et verrous"
FROM php:8.6-apache

RUN apt-get update -qq \
    && apt-get install -y --no-install-recommends git unzip libonig-dev \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring
# Pilote PDO pour MariaDB/MySQL
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring

# Composer (image officielle)
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Configuration PHP du laboratoire
COPY DOCKER_CONF/php.ini /usr/local/etc/php/conf.d/app.ini

# Racine web = dossier public/ ; src/, config/ et scripts/ ne sont pas servis
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

WORKDIR /var/www/html
EXPOSE 80
