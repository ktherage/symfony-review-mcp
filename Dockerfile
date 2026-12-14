FROM composer:latest AS composer

ENV COMPOSER_ALLOW_SUPERUSER 1

WORKDIR /srv

COPY . /srv

RUN composer install

FROM php:8.5-cli-alpine AS base

WORKDIR /srv

COPY --from=composer /srv /srv

ENV APP_ENV='prod'
ENV APP_DEBUG=0
ENV APP_VERSION='0.0.2'
ENV GITHUB_TOKEN=''
ENV QDRANT_DSN=''
ENV OLLAMA_DSN=''
ENV BLACKLISTED_PATTERN='[]'
ENV EMBEDDING_MODEL='hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0'
ENV EMBEDDING_DIMENSIONS=768
ENV QDRANT_COLLECTION='reviews'

CMD ["php", "bin/console", "mcp:server"]
