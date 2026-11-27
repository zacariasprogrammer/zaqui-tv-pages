# ZaquiTV on EthioDeploy — plain PHP + nginx.
# UNTESTED: written from the platform docs (nginx + PHP-FPM), not yet deployed.
FROM php:8.2-fpm
RUN apt-get update && apt-get install -y nginx && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo pdo_mysql
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY start.sh /start.sh
# Web files only, listed explicitly: the .sql files, README and build files
# stay in the repo but are NOT copied into the web root, so nobody can
# download them from the live site.
COPY index.html admin.html zaquiblock-admin.html manifest.json sw.js /var/www/html/
COPY icon-180.png icon-192.png icon-512.png icon-512-maskable.png /var/www/html/
COPY zaquitv-api.php /var/www/html/
WORKDIR /var/www/html
EXPOSE 80
CMD ["sh", "/start.sh"]
