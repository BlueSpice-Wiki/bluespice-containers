FROM composer:latest AS builder
COPY bin /usr/src/CollabpadsBackend/bin
COPY src /usr/src/CollabpadsBackend/src
COPY sql /usr/src/CollabpadsBackend/sql
COPY maintenance /usr/src/CollabpadsBackend/maintenance
COPY composer.json /usr/src/CollabpadsBackend/
COPY config.docker.php /usr/src/CollabpadsBackend/config.php
RUN cd /usr/src/CollabpadsBackend/ && composer update --no-dev --ignore-platform-reqs --optimize-autoloader

FROM php:8.5-cli-alpine
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
# ev: event loop without the 1024 file descriptor limit of stream_select()
RUN install-php-extensions pdo_mysql pdo_pgsql pcntl ev
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=builder --chown=1000:1000 /usr/src/CollabpadsBackend/ /usr/src/CollabpadsBackend/
WORKDIR /usr/src/CollabpadsBackend
USER 1000
EXPOSE 80 8090
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s \
	CMD wget -q -O /dev/null "http://127.0.0.1:${COLLABPADS_BACKEND_HEALTH_PORT:-8090}/health" || exit 1
# PHP is PID 1 (exec) and gets SIGTERM directly; restarts are the orchestrator's job
ENTRYPOINT [ "sh", "-c", "exec php -d memory_limit=\"${COLLABPADS_BACKEND_MEMORY_LIMIT:-1G}\" bin/server.php" ]
