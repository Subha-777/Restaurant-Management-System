FROM php:8.2-apache
RUN docker-php-ext-install mysqli && a2enmod rewrite
COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html/uploads /var/www/html/admin/uploads /var/www/html/user/images 2>/dev/null || true
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh
EXPOSE 10000
CMD ["docker-entrypoint.sh"]
