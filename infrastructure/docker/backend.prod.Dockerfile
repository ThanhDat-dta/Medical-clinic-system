FROM php:8.3-apache AS php-base

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev libzip-dev libicu-dev libpng-dev libjpeg-dev libfreetype6-dev libwebp-dev libonig-dev unzip curl \
    && docker-php-ext-configure intl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_pgsql zip intl gd mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

FROM php-base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-scripts

FROM php-base AS production
ENV APACHE_RUN_DIR=/var/run/apache2 \
    APACHE_LOCK_DIR=/var/lock/apache2 \
    APACHE_LOG_DIR=/var/log/apache2
WORKDIR /var/www/html
COPY --from=dependencies --chown=www-data:www-data /var/www/html /var/www/html
RUN printf 'Listen 8080\n' > /etc/apache2/ports.conf \
    && printf '<VirtualHost *:8080>\n\
    DocumentRoot /var/www/html/webroot\n\
    ErrorLog /proc/self/fd/2\n\
    CustomLog /proc/self/fd/1 combined\n\
</VirtualHost>\n' > /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/webroot>\n    AllowOverride All\n    Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf \
    && mkdir -p /var/run/apache2 /var/lock/apache2 /var/log/apache2 /var/www/html/logs /var/www/html/tmp /var/www/html/storage \
    && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2 /var/www/html/logs /var/www/html/tmp /var/www/html/storage
RUN printf 'upload_max_filesize=32M\npost_max_size=35M\nmemory_limit=256M\nexpose_php=Off\n' > /usr/local/etc/php/conf.d/uploads.ini
USER www-data
EXPOSE 8080
CMD ["apache2-foreground"]
