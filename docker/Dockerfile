# One PHP image for all five systems, with the PostgreSQL, MySQL and SQL Server drivers, and GD to make payment pictures smaller.
# The project folder is mounted into the container, so code changes apply without rebuilding.
FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl gnupg ca-certificates libpq-dev libicu-dev libzip-dev unzip unixodbc-dev \
        libjpeg62-turbo-dev libpng-dev libwebp-dev $PHPIZE_DEPS \
    && curl -fsSL --retry 5 https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft-prod.gpg \
    && curl -fsSL --retry 5 https://packages.microsoft.com/config/debian/12/prod.list -o /etc/apt/sources.list.d/mssql-release.list \
    && apt-get update && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_pgsql pdo_mysql intl zip bcmath pcntl gd exif \
    && pecl install sqlsrv pdo_sqlsrv && docker-php-ext-enable sqlsrv pdo_sqlsrv \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS && rm -rf /var/lib/apt/lists/* /tmp/pear

# Phone photos of payments are often 3-5 MB; PHP accepts only 2 MB unless told.
RUN printf 'upload_max_filesize=8M\npost_max_size=16M\n' > /usr/local/etc/php/conf.d/uploads.ini

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
ENV HOME=/tmp PHP_CLI_SERVER_WORKERS=6
EXPOSE 8000
