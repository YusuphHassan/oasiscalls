FROM php:8.3-cli-alpine

RUN apk add --no-cache sqlite-dev ffmpeg \
    && docker-php-ext-install pdo_sqlite

WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p /var/www/html/public /var/www/html/database \
    && touch /var/www/html/database/database.sqlite \
    && chmod -R 775 /var/www/html/database

EXPOSE 8000

CMD ["sh", "-c", "mkdir -p /var/www/html/public /var/www/html/database /var/www/html/database/recordings && php -d post_max_size=40M -d upload_max_filesize=30M -d memory_limit=256M -S 0.0.0.0:${PORT:-8000} -t /var/www/html/public /var/www/html/router.php"]
