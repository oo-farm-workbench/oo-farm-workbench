FROM php:8.4-cli-bookworm
RUN docker-php-ext-install pdo_mysql
WORKDIR /srv/workbench/public
CMD ["php", "-d", "display_errors=0", "-S", "0.0.0.0:8080", "-t", "/srv/workbench/public"]
