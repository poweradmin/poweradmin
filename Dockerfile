FROM dunglas/frankenphp:1.14.2-php8.4-alpine@sha256:c6dc5464075c8a1bb16d73c33be338990962709586514ac2232a991e585386f6

LABEL org.opencontainers.image.source="https://github.com/poweradmin/poweradmin"
LABEL org.opencontainers.image.licenses="GPL-3.0-or-later"

# Build extensions and remove their headers in the same layer.
RUN apk upgrade --no-cache \
    && apk add --no-cache --virtual .build-deps \
        gettext-dev \
        postgresql-dev \
        icu-dev \
        openldap-dev \
        libxml2-dev \
    && apk add --no-cache \
        ca-certificates \
        icu-data-full \
        icu-libs \
        gettext \
        libintl \
        sqlite \
        openssl \
        bash \
        mariadb-client \
        mariadb-connector-c \
        postgresql-client \
        libpq \
        libldap \
        libxml2 \
        su-exec \
    && install-php-extensions \
        gettext \
        gmp \
        intl \
        ldap \
        mysqli \
        pdo_mysql \
        pdo_pgsql \
    && apk del .build-deps \
    && rm -rf /var/cache/apk/*

# Keep Caddy state outside /config, which may contain a mounted settings file.
ENV XDG_CONFIG_HOME=/var/caddy \
    XDG_DATA_HOME=/var/caddy

# An arbitrary UID can use port 8080 without file capabilities. Root restores
# the bind capability at startup only when launching FrankenPHP.
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && setcap -r /usr/local/bin/frankenphp

# Install root-owned runtime files independently of the web application.
COPY --chmod=755 docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY docker/scripts/ /opt/poweradmin/scripts/
COPY --chmod=644 docker/config/Caddyfile /etc/caddy/Caddyfile
COPY --chmod=644 docker/config/00-poweradmin.ini "$PHP_INI_DIR/conf.d/00-poweradmin.ini"

# Keep a copy of the defaults outside the mountable config directory.
COPY --chmod=644 config/settings.defaults.php /usr/local/share/settings.defaults.php

WORKDIR /app
COPY --chown=www-data:0 . .

# Exclude build inputs from the document root. Group 0 supports arbitrary UIDs.
RUN rm -rf /app/docker /app/docker-entrypoint.sh \
    && mkdir -p /app/config /app/var /db /var/caddy/caddy \
    && chown www-data:0 /app /app/var /db /var/caddy /var/caddy/caddy \
    && chmod -R g+w /app/config /app/var /db /var/caddy

EXPOSE 80 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=5s --retries=3 \
    CMD ["/bin/bash", "/opt/poweradmin/scripts/poweradmin/healthcheck.sh"]

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
