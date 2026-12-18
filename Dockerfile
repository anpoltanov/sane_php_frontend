# syntax=docker/dockerfile:1

################################################################################
# Frontend assets (Encore). Copied into prod/test images only.
################################################################################
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json webpack.config.js ./
COPY assets ./assets
RUN npm ci && npm run build

################################################################################
# PHP + Apache + SANE + Imagick
################################################################################
# 17 Dec 2026 security release. Stay on 8.5: phpredis 6.3.0 does not compile on 8.6.
FROM php:8.5.14-apache AS base

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN chmod +x /usr/local/bin/install-php-extensions \
    && install-php-extensions gd intl mbstring opcache xml zip redis-6.3.0 imagick @composer-2

# php:8.5.14-apache is Debian Trixie; the old `sane` metapackage is gone.
# sane-utils provides scanimage and pulls in libsane1 / backend data.
RUN apt-get update \
    && apt-get install -y --no-install-recommends sane-utils imagemagick \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Allow PDF read/write so Imagick can export multi-page PDFs later.
RUN set -eux; \
    for policy in /etc/ImageMagick-6/policy.xml /etc/ImageMagick-7/policy.xml; do \
        if [ -f "$policy" ]; then \
            sed -i 's/rights="none" pattern="PDF"/rights="read|write" pattern="PDF"/' "$policy"; \
        fi; \
    done

RUN a2enmod rewrite
# Use committed .dist templates so the image builds in CI and stays
# environment-independent. Bind-mount local copies at deploy if needed.
COPY ./etc/apache2/docker-backend.conf.dist /etc/apache2/sites-enabled/000-default.conf
COPY ./etc/sane.d/dll.conf /etc/sane.d/dll.conf
COPY ./etc/sane.d/net.conf.dist /etc/sane.d/net.conf

################################################################################
# Dev: Xdebug, Symfony CLI, extra tools (not in prod)
################################################################################
FROM base AS dev
RUN install-php-extensions xdebug
RUN apt-get update \
    && apt-get install -y --no-install-recommends git vim iputils-ping \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN --mount=type=bind,source=bin/symfony_installer,target=bin/symfony_installer \
    bash bin/symfony_installer
RUN if [ -f /root/.symfony5/bin/symfony ]; then mv /root/.symfony5/bin/symfony /usr/local/bin/symfony; \
    elif [ -f /root/.symfony/bin/symfony ]; then mv /root/.symfony/bin/symfony /usr/local/bin/symfony; fi

RUN echo "xdebug.mode=develop,debug" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.start_with_request=trigger" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.discover_client_host=0" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.client_host=host.docker.internal" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.idekey=PHPSTORM" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.log=/var/www/html/var/log/xdebug.log" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.max_nesting_level=256" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
 && echo "xdebug.log_level=1" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini

COPY ./etc/php/php.ini-development "$PHP_INI_DIR/php.ini"
EXPOSE 9001
EXPOSE 9003
ENV COMPOSER_ALLOW_SUPERUSER=1

RUN chown www-data:www-data /var/www

USER www-data

RUN mkdir -p var/log
RUN chown -R www-data:www-data var

################################################################################
# Shared app copy for test/prod
################################################################################
FROM base AS pre-prod

USER www-data

COPY ./bin /var/www/html/bin
COPY ./config /var/www/html/config
COPY ./etc /var/www/html/etc
COPY ./public /var/www/html/public
COPY ./src /var/www/html/src
COPY ./templates /var/www/html/templates
RUN mkdir -p var/cache var/log
RUN chown -R www-data:www-data var

COPY ./.env /var/www/html/.env
COPY ./composer.json /var/www/html/composer.json
COPY ./composer.lock /var/www/html/composer.lock
COPY ./symfony.lock /var/www/html/symfony.lock

################################################################################
# Test image (includes PHPUnit)
################################################################################
FROM pre-prod AS test

COPY ./tests /var/www/html/tests
COPY ./phpunit.xml.dist /var/www/html/phpunit.xml.dist
COPY ./.env.test /var/www/html/.env.test
COPY --from=assets /app/public/build /var/www/html/public/build

USER root
RUN chown -R www-data:www-data /var/www/html
USER www-data

RUN --mount=type=cache,target=/tmp/cache \
    composer install --optimize-autoloader --no-interaction
RUN php bin/console assets:install --env=test

################################################################################
# Production image
################################################################################
FROM pre-prod AS prod

COPY --from=assets /app/public/build /var/www/html/public/build

USER root
RUN chown -R www-data:www-data /var/www/html
USER www-data

# --no-dev omits WebProfilerBundle / DebugBundle. Skip Composer auto-scripts:
# cache:clear would otherwise boot APP_ENV=dev from the copied .env and crash.
RUN --mount=type=cache,target=/tmp/cache \
    composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

# Replace local-dev .env so the image does not ship APP_ENV=dev or REDIS_URL.
# Compose / systemd environment variables still override these values at runtime.
COPY --chown=www-data:www-data ./.env.prod /var/www/html/.env

ENV APP_ENV=prod
ENV APP_DEBUG=0

# REDIS_URL is only for this build step (prod cache config requires the env var).
# It is not an ENV instruction and is not stored in the image.
# cache:warmup bakes the prod dump into the image. Compose must not mount a
# named volume over /var/www/html/var (persist var/log only) or that dump is
# replaced by a stale overlay that Symfony prod will not rebuild.
RUN REDIS_URL=redis://127.0.0.1 php bin/console assets:install --env=prod --no-debug \
    && REDIS_URL=redis://127.0.0.1 php bin/console cache:warmup --env=prod --no-debug

