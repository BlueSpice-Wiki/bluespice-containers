FROM alpine:3 AS builder

# We use SimpleSAMLphp SLIM version to reduce the image size
ENV SIMPLESAMLPHP_VERSION=2.5.5
ENV SIMPLESAMLPHP_URL=https://github.com/simplesamlphp/simplesamlphp/releases/download/v${SIMPLESAMLPHP_VERSION}/simplesamlphp-${SIMPLESAMLPHP_VERSION}-slim.tar.gz
ENV SIMPLESAMLPHP_SHA256=98176364b57cfd38b3b8e8e8ee55425a596d4b94cf3421828cb1f6c5a969347d

ENV PARALLELRUNJOBSSERVICE_URL=https://github.com/hallowelt/misc-parallel-runjobs-service/releases/download/2.1.4/parallel-runjobs-service
ENV PARALLELRUNJOBSSERVICE_SHA256=f918273335bd0161cc18379634ed5220be31277161d9b405129bcdd0b469e38c

ARG BLUESPICE_VERSION=5.2.x
ARG BLUESPICE_URL=https://github.com/BlueSpice-Wiki/bluespice-free-release.git

WORKDIR /build
ADD --checksum=sha256:${SIMPLESAMLPHP_SHA256} ${SIMPLESAMLPHP_URL} /build/simplesamlphp.tar.gz
ADD --checksum=sha256:${PARALLELRUNJOBSSERVICE_SHA256} ${PARALLELRUNJOBSSERVICE_URL} /build/parallel-runjobs-service
# HINT: Based on the type of URL, this can already be a tarball ( "Release-URL" ) or a git repository checkout ( "pre-release"/"custom-edition" )
ADD ${BLUESPICE_URL}#${BLUESPICE_VERSION} /build/bluespice

RUN mkdir -p /build/simplesamlphp && \
	tar -xzf /build/simplesamlphp.tar.gz -C /build/simplesamlphp --strip-components=1
RUN chmod -R g=u /build

FROM alpine:3 AS base
ENV LANG=C.UTF-8
ENV LC_ALL=C.UTF-8
ENV VERSION=85
RUN apk add \
	bash \
	ca-certificates \
	clamav-clamdscan \
	curl \
	diffutils \
	ghostscript \
	imagemagick \
	libc6-compat \
	nginx \
	openssl \
	php$VERSION \
	php$VERSION-apcu \
	php$VERSION-cli \
	php$VERSION-ctype \
	php$VERSION-curl \
	php$VERSION-exif \
	php$VERSION-fileinfo \
	php$VERSION-fpm \
	php$VERSION-gd \
	php$VERSION-gmp \
	php$VERSION-iconv \
	php$VERSION-intl \
	php$VERSION-json \
	php$VERSION-ldap \
	php$VERSION-mbstring \
	php$VERSION-mysqli \
	php$VERSION-pcntl \
	php$VERSION-pdo \
	php$VERSION-pdo_mysql \
	php$VERSION-pdo_pgsql \
	php$VERSION-pdo_sqlite \
	php$VERSION-pecl-excimer \
	php$VERSION-pecl-redis \
	php$VERSION-pgsql \
	php$VERSION-phar \
	php$VERSION-posix \
	php$VERSION-session \
	php$VERSION-simplexml \
	php$VERSION-sodium \
	php$VERSION-sqlite3 \
	php$VERSION-tokenizer \
	php$VERSION-xml \
	php$VERSION-xmlreader \
	php$VERSION-xmlwriter \
	php$VERSION-zip \
	poppler-utils \
	procps \
	python3 \
	rsvg-convert \
	tzdata \
	vim \
	vips-tools \
	&& echo "@testing https://dl-cdn.alpinelinux.org/alpine/edge/testing" >> /etc/apk/repositories \
	&& apk add php$VERSION-pecl-luasandbox@testing
RUN echo "@edge https://dl-cdn.alpinelinux.org/alpine/edge/main" >> /etc/apk/repositories \
	&& apk add openjpeg@edge
FROM base AS bluespice-prepare
ENV PATH="/app/bin:${PATH}"
ARG UID
ENV UID=1002
ARG USER
ENV USER=bluespice
ENV PATH="/app/bin:${PATH}"
ARG GID=0
ENV GID=$GID
ARG GROUPNAME=root
ENV GROUPNAME=$GROUPNAME

RUN grep -q "^${GROUPNAME}:" /etc/group || addgroup -g ${GID} ${GROUPNAME} \
	&& adduser -u $UID -G $GROUPNAME --shell /bin/bash --disabled-password --gecos "" $USER \
	&& addgroup $USER nginx \
	&& mkdir -p /app/bin /app/bluespice/w /app/conf /app/simplesamlphp \
	&& chown -R $USER:$GROUPNAME /app \
	&& chmod -R g=u /app \
	&& chmod -R 777 /var/log
COPY --chown=$USER:$GROUPNAME --from=builder /build/bluespice /app/bluespice/w
COPY --chown=$USER:$GROUPNAME --from=builder /build/simplesamlphp /app/simplesamlphp
RUN if [ -f /app/bluespice/w/extensions/SimpleSAMLphp/_simplesamlphp/public/api/session.php ]; then \
		mkdir -p /app/simplesamlphp/public/api && \
		cp /app/bluespice/w/extensions/SimpleSAMLphp/_simplesamlphp/public/api/session.php \
			/app/simplesamlphp/public/api/session.php && \
		chown -R $USER:$GROUPNAME /app/simplesamlphp/public && \
		chmod -R g=u /app/simplesamlphp/public; \
	fi
COPY --chown=$USER:$GROUPNAME --chmod=775 ./root-fs/app/bin /app/bin
COPY --chown=$USER:$GROUPNAME --chmod=666 ./root-fs/app/bin/config /app/bin/config
COPY --chown=$USER:$GROUPNAME ./root-fs/app/conf /app/conf
COPY --chown=$USER:$GROUPNAME ./root-fs/app/maintenance /app/maintenance
COPY --chown=$USER:$GROUPNAME ./root-fs/app/simplesamlphp/ /app/simplesamlphp
COPY --chown=$USER:$GROUPNAME --from=builder --chmod=775 /build/parallel-runjobs-service /app/bin
COPY ./root-fs/etc/php/8.x/fpm/php-fpm.conf /etc/php$VERSION
COPY ./root-fs/etc/php/8.x/fpm/pool.d/www.conf /etc/php$VERSION/php-fpm.d/
COPY ./root-fs/etc/nginx/nginx.conf /etc/nginx/nginx.conf
COPY ./root-fs/var/www/html /var/www/html

ENV BASH_ENV=/app/.env

RUN ln -sf /usr/sbin/php-fpm$VERSION /usr/bin/php-fpm \
	&& sed -i "s#/etc/php[0-9]*/#/etc/php$VERSION/#" /etc/php$VERSION/php-fpm.conf \
	&& mkdir /var/run/php \
	&& ln -sf /usr/bin/php$VERSION /usr/bin/php \
	&& ln -sf /usr/bin/php$VERSION /bin/php \
	&& mkdir -p /etc/nginx/sites-enabled \
	&& ln -s /app/conf/90-bluespice-overrides.ini /etc/php$VERSION/conf.d/90-bluespice-overrides.ini \
	&& ln -s /app/conf/nginx_bluespice /etc/nginx/sites-enabled/default \
	&& chown -R $USER:$GROUPNAME /var/run/php \
	&& chmod -R g=u /var/run/php /app/conf /app/simplesamlphp/config /app/simplesamlphp/metadata \
	&& mkdir -p /etc/clamav/ \
	&& ln -s /app/bin/config/clamd.conf /etc/clamav/clamd.conf \
	&& touch /app/.env \
	&& chown $USER:$GROUPNAME /app/.env \
	&& chmod 660 /app/.env \
	&& echo "umask 0002" >> /etc/bash/bashrc \
	&& sed -i '1isource /app/.env' /etc/bash/bashrc

# Infrastructure configuration is taken from `_bluespice/.env.infrastructure.<edition>` of the codebase.
# - INTERNAL_PRODUCT: Taken from `BLUESPICE-PRODUCT`. A build arg is only used for verification
# - INTERNAL_EDITION: Selects the edition. Defaults to `BLUESPICE-EDITION` (default edition of the codebase)
# - Other values: Can be overridden by build args with the same name (e.g. for custom builds)
# Values defined by the edition can not be changed at runtime (see `init-infrastructure-envs`).
# Intentionally left uninitialized
ARG INTERNAL_PRODUCT
ARG INTERNAL_EDITION
ARG INTERNAL_PARALLEL_RUNJOBS_SERVICE_MODE
ARG INTERNAL_ENABLE_FARM
ARG INTERNAL_ENABLE_FARM_SHARED_SEARCH
ARG INTERNAL_ENABLE_FARM_SHARED_USER_SESSION
ARG INTERNAL_ENABLE_FARM_SHARED_JOBQUEUE
ARG INTERNAL_ENABLE_FARM_SHARED_RESOURCES
ARG INTERNAL_FARM_INSTANCE_LIMIT
ARG INTERNAL_USER_LIMIT
ARG INTERNAL_BOOTSTRAPER
RUN /app/bin/init-infrastructure-envs build \
		/app/bluespice/w \
		/app/.env.infrastructure.build
FROM bluespice-prepare AS bluespice-final
# Build info: value of build arg BUILDINFO, `-` if not set
ARG BUILDINFO
RUN mkdir -p /image && echo "${BUILDINFO:--}" > /image/BUILDINFO

WORKDIR /app
USER bluespice
EXPOSE 9090
# hadolint ignore=DL3025
HEALTHCHECK --interval=30s --timeout=5s CMD probe-liveness
ENTRYPOINT ["/app/bin/entrypoint"]
