FROM php:8.3-apache

# さくらと同じく PDO MySQL。.htaccess(リライト・アクセス禁止)も有効にする
# GD は TCPDF が透過PNG(社印 company.png など)を扱うために必要
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpng-dev libjpeg-dev libfreetype6-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install pdo_mysql gd \
 && a2enmod rewrite \
 && printf '<Directory /var/www/html/>\n  AllowOverride All\n  Require all granted\n</Directory>\n' > /etc/apache2/conf-available/dev.conf \
 && a2enconf dev \
 && rm -rf /var/lib/apt/lists/*
