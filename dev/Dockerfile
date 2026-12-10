# Dev and CI image for compose.yaml and the "quality" CI job: a PHP 8.6.0 CLI (the official FrankenPHP 1.14.1
# image, the PHP of production), plus Composer, make, git and unzip, the zip extension that Composer needs to unpack
# the packages, mbstring for PHPUnit and pcov for "make coverage". pcov is off by default; "make coverage" switches it
# on (-d pcov.enabled=1).
FROM dunglas/frankenphp:1.14.1-php8.6.0

# Composer 2.11.3, the release of tools/composer.sha256sums, from the official Composer image. The digest pins
# the image index of the tag (docker buildx imagetools inspect composer/composer:2.11.3-bin).
COPY --from=composer/composer:2.11.3-bin@sha256:2990de2e55e336422625cdac47b76dcf66a19e5b624d9c8b2f2c30a016242a58 /composer /usr/local/bin/composer

# pcov 1.0.12 (the newest release) does not build on PHP 8.6, so it is built from a pinned commit of its repository
# (git checks the commit id). The build tools ($PHPIZE_DEPS) stay: make is one of them.
ARG PCOV_REPOSITORY=https://github.com/krakjoe/pcov.git
ARG PCOV_COMMIT=3795c08561d69ca7f55f693492de59a65a6a182d

RUN install-php-extensions zip mbstring \
    && apt-get update \
    && apt-get install -y --no-install-recommends make git unzip ca-certificates $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* \
    && git init --quiet /usr/src/pcov \
    && git -C /usr/src/pcov fetch --quiet --depth 1 "$PCOV_REPOSITORY" "$PCOV_COMMIT" \
    && git -C /usr/src/pcov checkout --quiet --detach FETCH_HEAD \
    && test "$(git -C /usr/src/pcov rev-parse HEAD)" = "$PCOV_COMMIT" \
    && cd /usr/src/pcov \
    && phpize \
    && ./configure --enable-pcov \
    && make -j"$(nproc)" \
    && make install \
    && cd / \
    && rm -rf /usr/src/pcov \
    && docker-php-ext-enable pcov \
    && printf 'pcov.enabled=0\n' > "$PHP_INI_DIR/conf.d/zz-pcov-off.ini"
