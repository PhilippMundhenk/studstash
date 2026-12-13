# syntax=docker/dockerfile:1

# Stage 1 runs on the builder's own architecture: it syntax-checks the PHP files (a broken file
# fails the build, not the first request) and assembles the tree the runtime stage copies.
FROM --platform=$BUILDPLATFORM alpine:3.25 AS build
RUN apk add --no-cache php83-cli
WORKDIR /src
COPY public/ public/
COPY src/ src/
COPY bin/ bin/
RUN find public src bin -name '*.php' -print0 | xargs -0 -n1 php83 -l >/dev/null \
 && mkdir -p /out && cp -r public /out/html && cp -r src bin /out/ \
 && chmod -R a+rX,go-w /out

# Stage 2: Alpine, lighttpd and php-cgi. Every PHP extension the app uses is installed:
# curl (sources), mbstring (search text), ctype, zlib (catalog dumps), simplexml (BrickLink XML
# imports); json is built into PHP. tests/php/ExtensionsTest.php checks the code against this list.
FROM alpine:3.25
RUN apk add --no-cache \
        lighttpd \
        php83 php83-cgi php83-curl php83-mbstring php83-ctype php83-zlib php83-openssl php83-simplexml php83-gd \
        su-exec tini tzdata \
 && { [ -e /usr/bin/php ] || ln -s php83 /usr/bin/php; } \
 && mkdir -p /var/log/studstash /data \
 && chmod 1777 /var/log/studstash && chmod 777 /data

COPY docker/lighttpd.conf /etc/lighttpd/lighttpd.conf
COPY docker/studstash.ini /etc/php83/conf.d/99-studstash.ini
# public/ is the document root; src/ and bin/ sit next to it, as in the repository. The code is
# owned by root: the web process cannot change it.
COPY --from=build /out/ /var/www/
COPY start.sh /start.sh
RUN chmod 755 /start.sh

# the version the status page and the health check report; the release workflow sets it
ARG VERSION=dev
ENV TZ=Etc/UTC \
    STUDSTASH_VERSION=$VERSION

# Where the sets live: /data. A volume mounted at the old /downloads is used instead when it holds
# something (start.sh); STUDSTASH_DATA_DIR and the old DOWNLOADS_DIR name any other folder.
# The container starts as root only to match the folder's owner: start.sh then drops to UID:GID
# (default 1000:1000), so lighttpd and php-cgi never run as root. `--user N:N` skips even that.
EXPOSE 80

# 1 only in the build published under the deprecated image name (release.yml); start.sh then prints a notice
ARG DEPRECATED_IMAGE=0
ENV STUDSTASH_DEPRECATED_IMAGE=$DEPRECATED_IMAGE

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD wget -q -O /dev/null "http://127.0.0.1:${STUDSTASH_PORT:-80}/api.php?action=health" || exit 1

ENTRYPOINT ["/sbin/tini", "--", "/start.sh"]
