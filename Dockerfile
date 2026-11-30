# Site statique Astro servi par nginx + script PHP d'envoi du formulaire de devis.

# 1. Construction du site (génère dist/)
FROM node:22-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

# 2. Dépendances PHP (PHPMailer)
FROM composer:2 AS vendor
WORKDIR /app
COPY php/composer.json ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist

# 3. Image finale : PHP-FPM + nginx
FROM php:8.3-fpm-alpine
RUN apk add --no-cache nginx \
	&& rm -f /etc/nginx/http.d/default.conf \
	&& printf 'expose_php = Off\n' > /usr/local/etc/php/conf.d/site.ini

COPY nginx.conf /etc/nginx/http.d/site.conf
COPY --from=vendor /app/vendor /var/www/vendor
COPY php/devis.php /var/www/php/devis.php
COPY --from=build /app/dist /usr/share/nginx/html

EXPOSE 80
CMD ["sh", "-c", "php-fpm -D && exec nginx -g 'daemon off;'"]
