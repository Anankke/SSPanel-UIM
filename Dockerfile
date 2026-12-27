# syntax=docker/dockerfile:1

# vendor/ is plain PHP and identical on every architecture, so Composer runs on the
# build host's native platform instead of under emulation.
FROM --platform=$BUILDPLATFORM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-autoloader --no-scripts --ignore-platform-reqs
COPY . .
# xcat tells by the earlier default templates what a site never changed in its copy.
RUN composer dump-autoload --no-dev --optimize \
    && mkdir config/appprofile.history \
    && for commit in $(git log --diff-filter=AM --format=%h -- config/appprofile.example.php); do \
        git show "$commit:config/appprofile.example.php" > "config/appprofile.history/$commit.php" || exit 1; \
    done \
    && rm -rf .git

FROM dunglas/frankenphp:1-php8.4-trixie

ARG TARGETARCH
ARG SUPERCRONIC_VERSION=v0.2.51

# pg_dump refuses a server newer than itself, so this is the newest release rather than Debian's.
RUN curl -fsSLo /usr/share/keyrings/pgdg.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && echo "deb [signed-by=/usr/share/keyrings/pgdg.asc] https://apt.postgresql.org/pub/repos/apt trixie-pgdg main" \
        > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends mariadb-client postgresql-client-19 \
    && rm -rf /var/lib/apt/lists/*

RUN install-php-extensions bcmath gmp opcache pcntl pdo_mysql pdo_pgsql redis yaml zip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# Checksums are the SHA1SUM values published with the supercronic release.
RUN set -eu; \
    case "$TARGETARCH" in \
        amd64) sha1=1692066e350a88ff4d7d6474fe3c7a6c41ec5e89 ;; \
        arm64) sha1=9d4c2000493215a1898502b2fc2dada3e8ea8c7a ;; \
        *) echo "unsupported architecture: $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /usr/local/bin/supercronic \
        "https://github.com/aptible/supercronic/releases/download/${SUPERCRONIC_VERSION}/supercronic-linux-${TARGETARCH}"; \
    echo "${sha1}  /usr/local/bin/supercronic" | sha1sum -c -; \
    chmod +x /usr/local/bin/supercronic

WORKDIR /app
COPY --from=vendor /app /app

RUN --mount=type=bind,from=composer:2,source=/usr/bin/composer,target=/usr/local/bin/composer \
    composer check-platform-reqs --no-dev

# Site configuration lives in the data volume; the code tree stays root-owned and read-only.
RUN ln -s /data/sspanel/.config.php config/.config.php \
    && ln -s /data/sspanel/appprofile.php config/appprofile.php \
    && ln -s /data/sspanel/surge.conf config/surge.conf \
    && ln -s /data/sspanel/surfboard.conf config/surfboard.conf \
    && ln -s /data/sspanel/backups storage/backups \
    && ln -s /data/sspanel/maintenance storage/maintenance \
    && ln -s /data/sspanel/geoip storage/geoip \
    && mkdir -p /data/sspanel /data/caddy /config/caddy \
    && chown -R www-data:www-data /data /config storage/framework

USER www-data

ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--config", "/app/docker/Caddyfile", "--adapter", "caddyfile"]
