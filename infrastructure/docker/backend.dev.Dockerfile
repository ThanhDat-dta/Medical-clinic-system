FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libpq-dev libzip-dev libicu-dev libpng-dev libjpeg-dev libfreetype6-dev libwebp-dev unzip git curl \
    && docker-php-ext-configure intl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_pgsql zip intl gd \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

RUN printf 'upload_max_filesize=32M\npost_max_size=35M\nmemory_limit=256M\n' > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

RUN install -d -o www-data -g www-data -m 0700 /var/www/private-files

COPY . .
RUN mkdir -p logs \
    && chown -R www-data:www-data logs \
    && chmod 775 logs
RUN composer install --no-interaction --prefer-dist

RUN printf '<VirtualHost *:80>\n\
    DocumentRoot /var/www/html/webroot\n\
    ErrorLog /proc/self/fd/2\n\
    CustomLog /proc/self/fd/1 combined\n\
</VirtualHost>\n' > /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/webroot>\n    AllowOverride All\n    Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf

EXPOSE 80
CMD ["apache2-foreground"]
