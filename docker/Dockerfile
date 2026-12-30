# CAD Repo add-on for FCMS.
# Runtime pin matches tism-steps: PHP 8.2 reaches EOL on 31 Dec 2026, so this
# image uses the same php:8.5.13-apache pin rather than floating php:8.2-apache.
FROM php:8.5.13-apache

ARG SOLIDCRAFT_VERSION=0.78.0
ARG SOLIDCRAFT_CLI_SHA256=1be16b34e13eb7b1f2c6f1d7f6e699a14f9d4445a63b28e594eb0766913265ef
ARG SOLIDCRAFT_WEB_SHA256=9c2a8c1eb42c49932fe9fa2313230494e6b29f265a5b2d32e5f5fa811887b74e

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip curl ca-certificates python3 \
    && a2enmod rewrite headers remoteip \
    && rm -rf /var/lib/apt/lists/*

# Headless CLI (linux x86_64) and the self-hosted browser editor.
# The editor lives outside the document root so the ./public bind mount cannot hide it.
# PHP serves /editor/ only to a signed-in session.
RUN set -eux; \
    cd /tmp; \
    curl -fsSL -o cli.tgz "https://github.com/tangency-labs/solidcraft/releases/download/v${SOLIDCRAFT_VERSION}/solidcraft-cli-${SOLIDCRAFT_VERSION}-linux-x86_64.tar.gz"; \
    echo "${SOLIDCRAFT_CLI_SHA256}  cli.tgz" | sha256sum -c -; \
    tar -xzf cli.tgz; \
    install -m 0755 "solidcraft-cli-${SOLIDCRAFT_VERSION}-linux-x86_64/solidcraft-cli" /usr/local/bin/solidcraft-cli; \
    curl -fsSL -o web.zip "https://github.com/tangency-labs/solidcraft/releases/download/v${SOLIDCRAFT_VERSION}/solidcraft-web-${SOLIDCRAFT_VERSION}.zip"; \
    echo "${SOLIDCRAFT_WEB_SHA256}  web.zip" | sha256sum -c -; \
    unzip -q web.zip; \
    mkdir -p /opt/solidcraft-editor; \
    cp -a "solidcraft-web-${SOLIDCRAFT_VERSION}/." /opt/solidcraft-editor/; \
    rm -rf /tmp/cli.tgz /tmp/web.zip /tmp/solidcraft-cli-${SOLIDCRAFT_VERSION}-linux-x86_64 /tmp/solidcraft-web-${SOLIDCRAFT_VERSION}; \
    solidcraft-cli --version; \
    git config --system --add safe.directory /var/www/designs; \
    git config --system --add safe.directory '*'

COPY cad-security.ini /usr/local/etc/php/conf.d/zz-cad-security.ini
COPY https_bootstrap.ini /usr/local/etc/php/conf.d/zz-cad-https-bootstrap.ini
COPY cad-apache-harden.conf /etc/apache2/conf-available/cad-harden.conf
RUN a2enconf cad-harden

WORKDIR /var/www/html
