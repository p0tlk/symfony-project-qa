FROM composer:2 AS composer

FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends aspell aspell-en python3 unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY tools/composer.json /opt/qa/tools/composer.json
RUN php -r 'foreach (["mbstring", "dom", "SimpleXML", "xml", "xmlwriter"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: $extension\n"); exit(1); } }' \
    && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/tmp/qa-composer-cache composer install \
        --working-dir=/opt/qa/tools --no-interaction --no-progress --prefer-dist \
    && COMPOSER_ALLOW_SUPERUSER=1 composer check-platform-reqs --working-dir=/opt/qa/tools \
    && rm -rf /tmp/qa-composer-cache

COPY runtime/ /opt/qa/runtime/

LABEL org.codex.personal-qa=true
ENV HOME=/tmp
WORKDIR /project
USER 65532:65532
ENTRYPOINT ["php", "/opt/qa/runtime/qa.php"]
