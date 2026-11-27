#!/bin/sh
set -e
# EthioDeploy hands the container a $PORT; nginx listens on it.
sed -i "s/listen 80;/listen ${PORT:-80};/" /etc/nginx/conf.d/default.conf
php-fpm -D
exec nginx -g 'daemon off;'
