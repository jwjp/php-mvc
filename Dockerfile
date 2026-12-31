# 로컬 체험(compose.yaml)과 운영(compose.prod.yaml)에서 함께 쓰는 이미지입니다.
FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app
COPY Variety/resources/libs/composer.json Variety/resources/libs/composer.lock Variety/resources/libs/
RUN composer --working-dir=Variety/resources/libs install --no-dev --no-interaction --ignore-platform-reqs

FROM php:8.5-apache
# 기본 이미지가 나온 뒤의 보안 업데이트도 받습니다. 매주 다시 만드는 이미지에 반영됩니다.
RUN apt-get update && apt-get upgrade -y && apt-get dist-clean \
    && docker-php-ext-install pdo_mysql \
    && a2enmod rewrite remoteip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
WORKDIR /app
COPY . .
COPY --from=vendor /app/Variety/resources/libs/vendor Variety/resources/libs/vendor
RUN install -d -o www-data -g www-data storage/uploads \
    && install -d -m 0700 -o www-data -g www-data storage/sessions
ENV PHP_MVC_CONFIG=/app/docker/app.ini
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --start-interval=2s \
    CMD curl -fsS -o /dev/null http://127.0.0.1/css/board.css
CMD ["sh", "-c", "php bin/console.php migrate && exec apache2-foreground ${TRUST_PROXY:+-DTRUST_PROXY}"]
