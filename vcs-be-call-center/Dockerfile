# Backend CTI Call Center - PHP 8.5 + Apache
FROM php:8.5-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libzip-dev tzdata sox libsox-fmt-all mpg123 \
 && docker-php-ext-install pdo_mysql sockets zip \
 && rm -rf /var/lib/apt/lists/*

ENV TZ=Asia/Ho_Chi_Minh \
    APACHE_DOCUMENT_ROOT=/var/www/html/public \
    COMPOSER_ALLOW_SUPERUSER=1

RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
 && a2enmod rewrite headers \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Cài thư viện trước để tận dụng cache khi chỉ đổi code
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --optimize --no-dev \
 && mkdir -p public/uploads/recordings storage/logs/alerts \
 && chown -R www-data:www-data storage bootstrap/cache public/uploads/recordings

# Cấu hình PHP bảo mật (open_basedir, disable_functions) áp sau cùng: nếu áp sớm sẽ chặn Composer lúc build
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-cti.ini"

EXPOSE 80
