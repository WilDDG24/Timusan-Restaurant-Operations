FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql && a2enmod rewrite

COPY Timusan_Restaurant_Capstone/restaurant_pos/ /var/www/html/

EXPOSE 10000

CMD ["sh", "-c", "sed -i \"s/Listen 80/Listen ${PORT:-10000}/g\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT:-10000}>/g\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
