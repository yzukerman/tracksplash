FROM php:8.3-apache

# Install PDO MySQL/MariaDB driver (cURL and OpenSSL are built into php:8.3-apache)
RUN docker-php-ext-install pdo pdo_mysql

# Enable Apache mod_rewrite for public/.htaccess routing
RUN a2enmod rewrite

# Point Apache DocumentRoot to /var/www/html/public (matching IONOS layout)
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Enforce UTC timezone so stat_date and cron delta calculations match production
RUN echo "date.timezone = UTC" > /usr/local/etc/php/conf.d/timezone.ini
