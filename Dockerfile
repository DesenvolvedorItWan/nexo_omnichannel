FROM node:24-bookworm-slim AS ui
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY index.html vite.config.ts tsconfig.json ./
COPY src ./src
COPY backend-laravel/resources/js/webchat.js ./backend-laravel/resources/js/webchat.js
RUN npm run build

FROM php:8.4-apache-bookworm AS php-base
RUN apt-get update && apt-get install -y --no-install-recommends curl ffmpeg clamav clamav-freshclam ca-certificates unixodbc-dev libzip-dev libonig-dev unzip \
 && curl -fsSL https://packages.microsoft.com/config/debian/12/packages-microsoft-prod.deb -o /tmp/ms.deb \
 && dpkg -i /tmp/ms.deb && apt-get update \
 && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
 && rm -f /tmp/ms.deb && apt-get clean
RUN docker-php-ext-install -j2 pcntl zip opcache
RUN MAKE="make -j2" pecl install sqlsrv pdo_sqlsrv && docker-php-ext-enable sqlsrv pdo_sqlsrv \
 && php -r 'foreach (["pcntl","posix","pdo_sqlsrv","mbstring","sodium"] as $ext) if (!extension_loaded($ext)) exit(1);' \
 && sed -i 's/ combined$/ nexo/' /etc/apache2/sites-available/000-default.conf \
 && printf 'LogFormat "%%m %%>s %%D" nexo\n' > /etc/apache2/conf-enabled/nexo-log.conf \
 && a2enmod rewrite headers \
 && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /var/www/html/public>\nAllowOverride All\nOptions -Indexes +FollowSymLinks\n</Directory>\n' > /etc/apache2/conf-enabled/nexo.conf \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
RUN ffprobe -version >/dev/null && php -r 'exit(extension_loaded("zip") && class_exists("ZipArchive") ? 0 : 1);'
RUN printf 'upload_max_filesize=100M\npost_max_size=102M\nmax_file_uploads=1\n' > "$PHP_INI_DIR/conf.d/hsm.ini" \
 && printf '<LocationMatch "^/(?!api/admin/company/meta/media$)">\nLimitRequestBody 16777216\n</LocationMatch>\n<Location "/api/admin/company/meta/media">\nLimitRequestBody 106954752\n</Location>\n' > /etc/apache2/conf-enabled/hsm.conf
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
RUN sed -i 's/\r$//' bootstrap/scan-upload.sh \
 && sed -i '/^NotifyClamd[[:space:]]/d' /etc/clamav/freshclam.conf \
 && install -m 755 bootstrap/scan-upload.sh /usr/local/bin/nexo-scan \
 && clamscan --version && php bootstrap/directories.php \
 && mkdir -p storage/app/private \
 && chown -R www-data:www-data storage bootstrap/cache
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
HEALTHCHECK --interval=20s --timeout=5s --start-period=15s --retries=3 CMD curl -fsS --max-time 4 http://127.0.0.1/up >/dev/null || exit 1
CMD ["apache2-foreground"]
