FROM php:8.3-cli-alpine

RUN apk add --no-cache sqlite-dev \
    && docker-php-ext-install pdo_sqlite

WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p /var/www/html/public /var/www/html/database \
    && touch /var/www/html/database/database.sqlite \
    && chmod -R 775 /var/www/html/database

EXPOSE 8000

CMD ["sh", "-c", "mkdir -p /var/www/html/public /var/www/html/database && php -S 0.0.0.0:${PORT:-8000} -t /var/www/html/public /var/www/html/router.php"]
