FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --no-scripts

FROM dunglas/frankenphp:php8.4-alpine
WORKDIR /app
RUN apk upgrade --no-cache
RUN install-php-extensions pdo_mysql
COPY . .
COPY start.sh /usr/local/bin/start-app
COPY --from=vendor /app/vendor ./vendor
RUN cp $PHP_INI_DIR/php.ini-production $PHP_INI_DIR/php.ini
RUN chmod +x /usr/local/bin/start-app
ENV SERVER_NAME=:80
ENTRYPOINT ["start-app"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
HEALTHCHECK  --interval=10s --timeout=3s --start-period=15s --retries=3 CMD curl -f http://localhost/up || exit 1
