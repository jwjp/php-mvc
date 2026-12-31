# 체험과 개발용 이미지입니다. compose.yaml에서 MySQL, Mailpit과 함께 실행합니다.
FROM composer:2 AS vendor
WORKDIR /app
COPY Variety/resources/libs/composer.json Variety/resources/libs/composer.lock Variety/resources/libs/
RUN composer --working-dir=Variety/resources/libs install --no-dev --no-interaction --ignore-platform-reqs

FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
WORKDIR /app
COPY . .
COPY --from=vendor /app/Variety/resources/libs/vendor Variety/resources/libs/vendor
RUN install -d -o www-data -g www-data storage/uploads
ENV PHP_MVC_CONFIG=/app/docker/app.ini
EXPOSE 80
CMD ["sh", "-c", "php bin/console.php migrate && exec apache2-foreground"]
