FROM node:24-bookworm-slim AS ui
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY index.html vite.config.ts tsconfig.json ./
COPY src ./src
RUN npm run build

FROM php:8.4-apache-bookworm AS php-base
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates unixodbc-dev libzip-dev libonig-dev unzip \
 && curl -fsSL https://packages.microsoft.com/config/debian/12/packages-microsoft-prod.deb -o /tmp/ms.deb \
 && dpkg -i /tmp/ms.deb && apt-get update \
 && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
 && docker-php-ext-install pcntl zip opcache \
 && pecl install sqlsrv pdo_sqlsrv && docker-php-ext-enable sqlsrv pdo_sqlsrv \
 && php -r 'foreach (["pcntl","posix","pdo_sqlsrv","mbstring","sodium"] as $ext) if (!extension_loaded($ext)) exit(1);' \
 && a2enmod rewrite headers \
 && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\nAllowOverride All\nOptions -Indexes +FollowSymLinks\n</Directory>\n' > /etc/apache2/conf-enabled/nexo.conf \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
WORKDIR /var/www/html

FROM php-base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY backend-laravel/composer.json backend-laravel/composer.lock backend-laravel/artisan ./
COPY backend-laravel/app/ app/
COPY backend-laravel/bootstrap/ bootstrap/
COPY backend-laravel/config/ config/
COPY backend-laravel/database/ database/
COPY backend-laravel/public/ public/
COPY backend-laravel/resources/ resources/
COPY backend-laravel/routes/ routes/
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader

FROM php-base
COPY --from=dependencies /var/www/html/ ./
COPY --from=ui /build/backend-laravel/public/nexo-ui ./public/nexo-ui
RUN php bootstrap/directories.php \
 && chown -R www-data:www-data storage bootstrap/cache
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
CMD ["apache2-foreground"]
