# syntax=docker/dockerfile:1
FROM composer:2 AS vendor

WORKDIR /srv

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY bin bin
COPY src src
RUN composer dump-autoload --no-dev --classmap-authoritative

FROM php:8.5-cli-alpine

WORKDIR /srv

# stdout carries the MCP stdio protocol: PHP errors must never land there.
RUN echo 'display_errors=stderr' > "$PHP_INI_DIR/conf.d/zz-stderr.ini"

COPY --from=vendor /srv /srv

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    GITHUB_TOKEN='' \
    QDRANT_DSN='' \
    OLLAMA_DSN='' \
    GITHUB_PULL_REQUEST_TTL=86400 \
    GITHUB_REVIEW_TTL=31536000 \
    EMBEDDING_MODEL='hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0' \
    EMBEDDING_DIMENSIONS=768 \
    QDRANT_COLLECTION='reviews'

ARG APP_VERSION=dev
ENV APP_VERSION=$APP_VERSION

# No FrameworkBundle, so no cache:warmup: booting the kernel compiles the prod container.
RUN mkdir -p var/log \
    && php -r 'require "vendor/autoload.php"; (new Ktherage\SymfonyReviewMcp\Kernel("prod", false))->boot();' \
    # world-writable so `docker run --user <host uid>` (make inspector) can write sessions and logs too
    && chmod -R a+rwX var

USER www-data

CMD ["php", "bin/console", "mcp:server"]
