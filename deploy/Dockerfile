FROM php:8.1-apache

# 扩展：pdo_mysql / mbstring / gd / zip 等（系统组件离线可用，不需要 Composer）
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpng-dev libzip-dev libonig-dev unzip \
 && docker-php-ext-install pdo_mysql mbstring gd zip \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

# 文档根必须是 public/
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# 让 public/.htaccess 生效（重写 + 隐藏文件保护）
RUN printf '\n<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\n' >> /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html/

# 运行期目录（安装器/程序自己也会建）
RUN mkdir -p storage/{logs,exports,imports,inbox,tmp,locks,uploads,reports,dist} \
 && chown -R www-data:www-data storage \
 && chmod -R 775 storage

COPY deploy/docker-entrypoint.sh /usr/local/bin/live-entrypoint
RUN chmod +x /usr/local/bin/live-entrypoint

EXPOSE 80
ENTRYPOINT ["live-entrypoint"]
CMD ["apache2-foreground"]
