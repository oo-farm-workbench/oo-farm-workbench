FROM php:8.4-cli-bookworm
RUN docker-php-ext-install pdo_mysql \
    && apt-get update && apt-get install -y --no-install-recommends mariadb-client \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /srv/workbench/public
CMD ["php", "-d", "display_errors=0", "-S", "0.0.0.0:8080", "-t", "/srv/workbench/public"]
