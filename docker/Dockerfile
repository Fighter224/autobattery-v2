# One PHP image for all five systems, with the PostgreSQL, MySQL and SQL Server drivers.
# The project folder is mounted into the container, so code changes apply without rebuilding.
FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl gnupg ca-certificates libpq-dev libicu-dev libzip-dev unzip unixodbc-dev $PHPIZE_DEPS \
    && curl -fsSL --retry 5 https://packages.microsoft.com/keys/microsoft.asc | gpg --dearmor -o /usr/share/keyrings/microsoft-prod.gpg \
    && curl -fsSL --retry 5 https://packages.microsoft.com/config/debian/12/prod.list -o /etc/apt/sources.list.d/mssql-release.list \
    && apt-get update && ACCEPT_EULA=Y apt-get install -y --no-install-recommends msodbcsql18 \
    && docker-php-ext-install pdo_pgsql pdo_mysql intl zip bcmath pcntl \
    && pecl install sqlsrv pdo_sqlsrv && docker-php-ext-enable sqlsrv pdo_sqlsrv \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
ENV HOME=/tmp PHP_CLI_SERVER_WORKERS=6
EXPOSE 8000
