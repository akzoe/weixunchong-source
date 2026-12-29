FROM php:7.4.33-cli@sha256:620a6b9f4d4feef2210026172570465e9d0c1de79766418d3affd09190a7fda5

# Bullseye's retired security package versions live in Debian's signed archive.
# Keep the pinned PHP runtime; reject unsigned repositories but allow archived
# Release metadata whose Valid-Until date has passed.
RUN sed -i \
        -e 's|http://deb.debian.org/debian-security|https://archive.debian.org/debian-security|g' \
        -e 's|http://deb.debian.org/debian|https://archive.debian.org/debian|g' \
        /etc/apt/sources.list \
    && apt-get -o Acquire::Check-Valid-Until=false update \
    && apt-get install -y --no-install-recommends git rsync unzip libjpeg62-turbo-dev libpng-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install mysqli gd pcntl \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /workspace
