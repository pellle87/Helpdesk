# Helpdesk container image.
# En image, två roller som väljs med kommandot:
#   web    - nginx + php-fpm
#   worker - hämtar mail, skickar mailkön och söker efter uppdateringar (var 60:e sekund)
# Debian trixie har OpenSSL 3.5: kvantsäker TLS (X25519MLKEM768) för utgående anslutningar och ML-DSA för signerade releaser
FROM php:8.3-fpm-trixie

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        nginx \
        tini \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        curl \
        openssl \
        mariadb-client \
        ca-certificates \
        util-linux \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql zip opcache gd \
 && rm -rf /var/lib/apt/lists/* \
 && ln -sf /dev/stdout /var/log/nginx/access.log \
 && ln -sf /dev/stderr /var/log/nginx/error.log

COPY docker/nginx.conf      /etc/nginx/nginx.conf
COPY docker/php-fpm.conf    /usr/local/etc/php-fpm.d/zz-helpdesk.conf
COPY docker/php.ini         /usr/local/etc/php/conf.d/zz-helpdesk.ini
COPY docker/entrypoint.sh   /docker-entrypoint.sh
COPY docker/healthcheck.sh  /healthcheck.sh
COPY helpdesk/              /var/www/helpdesk/

RUN chmod +x /docker-entrypoint.sh /healthcheck.sh \
 && chown -R www-data:www-data /var/www/helpdesk \
 && mkdir -p /data \
 && chown www-data:www-data /data

ENV HELPDESK_CONTAINER=1 \
    TZ=Europe/Stockholm

WORKDIR /var/www/helpdesk
VOLUME /data
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 CMD ["/healthcheck.sh"]

ENTRYPOINT ["/usr/bin/tini", "--", "/docker-entrypoint.sh"]
CMD ["web"]
