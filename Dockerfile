# PatchTracker container image: nginx + php-fpm.
# Debian trixie has OpenSSL 3.5: post-quantum TLS (X25519MLKEM768) for outgoing
# connections and ML-DSA for verifying signed releases.
FROM php:8.3-fpm-trixie

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        nginx \
        tini \
        libzip-dev \
        curl \
        openssl \
        ca-certificates \
        util-linux \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql zip opcache \
 && rm -rf /var/lib/apt/lists/* \
 && ln -sf /dev/stdout /var/log/nginx/access.log \
 && ln -sf /dev/stderr /var/log/nginx/error.log

COPY docker/nginx.conf      /etc/nginx/nginx.conf
COPY docker/php-fpm.conf    /usr/local/etc/php-fpm.d/zz-patchtracker.conf
COPY docker/php.ini         /usr/local/etc/php/conf.d/zz-patchtracker.ini
COPY docker/entrypoint.sh   /docker-entrypoint.sh
COPY docker/healthcheck.sh  /healthcheck.sh
COPY VERSION index.php      /var/www/patchtracker/
COPY public/                /var/www/patchtracker/public/
COPY src/                   /var/www/patchtracker/src/
COPY sql/                   /var/www/patchtracker/sql/
COPY lang/                  /var/www/patchtracker/lang/
COPY config/                /var/www/patchtracker/config/

RUN chmod +x /docker-entrypoint.sh /healthcheck.sh \
 && rm -f /var/www/patchtracker/config/config.php \
 && chown -R root:root /var/www/patchtracker \
 && mkdir -p /data \
 && chown www-data:www-data /data

ENV PATCHTRACKER_CONTAINER=1 \
    PATCHTRACKER_DATA_DIR=/data \
    TZ=Europe/Stockholm

WORKDIR /var/www/patchtracker
VOLUME /data
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 CMD ["/healthcheck.sh"]

ENTRYPOINT ["/usr/bin/tini", "--", "/docker-entrypoint.sh"]
