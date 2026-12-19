ARG PHP_VERSION=8.5

FROM php:${PHP_VERSION}-cli-trixie

ARG PHP_VERSION
ARG PIE_VERSION=1.4.9
ARG PIE_CHECKSUM=19a31ddd4bfd08b9eb5eaad2e5f63e76e7919cae7683852da41c80da704ad6c0
ARG PROTOBUF_VERSION=5.36.1

ENV DEBIAN_FRONTEND=noninteractive

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

RUN set -eux; \
    apt-get update; \
    apt-get install --yes --no-install-recommends \
        ca-certificates \
        curl \
        fswatch \
        git \
        libavif-dev \
        libbrotli-dev \
        libc-ares-dev \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libgmp-dev \
        libheif-plugin-aomenc \
        libheif-plugin-x265 \
        libicu-dev \
        libjpeg-dev \
        liblz4-dev \
        liblzf-dev \
        libmagickwand-dev \
        libncurses6 \
        libpng-dev \
        libpq-dev \
        libsqlite3-dev \
        libssh2-1-dev \
        libssl-dev \
        libtool \
        libwebp-dev \
        libzstd-dev \
        mariadb-client-compat \
        pkg-config \
        procps \
        sqlite3 \
        sqv \
        unzip \
        zlib1g-dev; \
    rm -rf /var/lib/apt/lists/*

# pg_dump can dump older servers but not newer ones, so install pgdg's newest stable client.
RUN set -eux; \
    install -d /usr/share/postgresql-common/pgdg; \
    curl --fail --location --retry 5 --retry-all-errors --retry-max-time 180 \
        https://www.postgresql.org/media/keys/ACCC4CF8.asc \
        --output /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc; \
    . /etc/os-release; \
    printf 'Types: deb\nURIs: https://apt.postgresql.org/pub/repos/apt\nSuites: %s-pgdg\nComponents: main\nSigned-By: /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc\n' "$VERSION_CODENAME" \
        > /etc/apt/sources.list.d/pgdg.sources; \
    apt-get update; \
    apt-get install --yes --no-install-recommends postgresql-client; \
    rm -rf /var/lib/apt/lists/*

# The release key expires on 2027-10-23; update its URL when Oracle renews it.
# Resolve patch releases from signed APT metadata while keeping Oracle's tools separate.
RUN set -eux; \
    curl --fail --location --retry 5 --retry-all-errors --retry-max-time 180 \
        https://repo.mysql.com/RPM-GPG-KEY-mysql-2025 \
        --output /tmp/mysql-release-key.asc; \
    . /etc/os-release; \
    printf 'Types: deb\nURIs: https://repo.mysql.com/apt/debian/\nSuites: %s\nComponents: mysql-8.4-lts\nSigned-By: /tmp/mysql-release-key.asc\n' "$VERSION_CODENAME" \
        > /etc/apt/sources.list.d/mysql-client.sources; \
    apt-get update; \
    mysql_package_version="$(apt-cache show --no-all-versions mysql-community-client | sed -n 's/^Version: //p')"; \
    mysql_version="${mysql_package_version%%-*}"; \
    mysql_archive="mysql-${mysql_version}-linux-glibc2.28-x86_64-minimal.tar.xz"; \
    curl --fail --location --retry 5 --retry-all-errors --retry-max-time 180 \
        "https://cdn.mysql.com/Downloads/MySQL-8.4/${mysql_archive}" \
        --output /tmp/mysql.tar.xz; \
    curl --fail --location --retry 5 --retry-all-errors --retry-max-time 180 \
        "https://cdn.mysql.com/Downloads/MySQL-8.4/${mysql_archive}.asc" \
        --output /tmp/mysql.tar.xz.asc; \
    sqv --keyring /tmp/mysql-release-key.asc /tmp/mysql.tar.xz.asc /tmp/mysql.tar.xz; \
    mkdir -p /opt/mysql; \
    tar -xJf /tmp/mysql.tar.xz --strip-components=1 -C /opt/mysql; \
    rm /etc/apt/sources.list.d/mysql-client.sources /tmp/mysql-release-key.asc /tmp/mysql.tar.xz /tmp/mysql.tar.xz.asc; \
    rm -r /var/lib/apt/lists

RUN set -eux; \
    bundled_extensions=(pcntl intl gmp pdo_mysql pdo_sqlite sqlite3 sockets bcmath fileinfo); \
    bundled_extensions_to_install=(); \
    for extension in "${bundled_extensions[@]}"; do \
        if ! php -r "exit(extension_loaded('${extension}') ? 0 : 1);"; then \
            bundled_extensions_to_install+=("${extension}"); \
        fi; \
    done; \
    if ! php -r 'exit(extension_loaded("gd") && function_exists("imagewebp") && function_exists("imageavif") ? 0 : 1);'; then \
        bundled_extensions_to_install+=(gd); \
        docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp --with-avif; \
    fi; \
    if (( ${#bundled_extensions_to_install[@]} > 0 )); then \
        docker-php-ext-install -j"$(nproc)" "${bundled_extensions_to_install[@]}"; \
    fi

# PECL refuses to replace an older installed release unless forced.
RUN set -eux; \
    if ! php -r "exit(extension_loaded('protobuf') && version_compare((string) phpversion('protobuf'), '${PROTOBUF_VERSION}', '>=') ? 0 : 1);"; then \
        MAKEFLAGS="-j$(nproc)" pecl install --force "protobuf-${PROTOBUF_VERSION}"; \
        docker-php-ext-enable protobuf; \
    fi

RUN set -eux; \
    curl \
        --connect-timeout 15 \
        --fail \
        --location \
        --retry 5 \
        --retry-all-errors \
        --retry-max-time 180 \
        --show-error \
        "https://github.com/php/pie/releases/download/${PIE_VERSION}/pie.phar" \
        --output /tmp/pie.phar; \
    printf '%s  %s\n' "${PIE_CHECKSUM}" /tmp/pie.phar | sha256sum --check; \
    # Install igbinary before phpredis so phpredis links against its headers.
    php /tmp/pie.phar install --no-interaction 'igbinary/igbinary:^3.2.17@RC'; \
    php /tmp/pie.phar install --no-interaction phpredis/phpredis \
        --enable-redis-igbinary \
        --enable-redis-lzf \
        --with-liblzf=yes \
        --enable-redis-zstd \
        --enable-redis-lz4 \
        --with-liblz4=yes; \
    for pie_package in wikimedia/excimer imagick/imagick iliaal/phpser iliaal/fastjson iliaal/fast_uuid; do \
        php /tmp/pie.phar install --no-interaction "${pie_package}"; \
    done; \
    rm /tmp/pie.phar

# The base image does not include Composer; pull the latest binary so the cooldown policy works.
COPY --from=composer/composer:latest-bin /composer /usr/local/bin/composer

# Declare Swoole args and labels right before the source build so changing the ref reuses prior layers.
# v6.3.2
ARG SWOOLE_REF=864072a0e8fa8d703a1bbd23a1f05402bf433229
ARG SWOOLE_VERSION=6.3.2
ARG SWOOLE_EXPECT_EXACT=true

LABEL org.opencontainers.image.source="https://github.com/hypervel/components"
LABEL org.opencontainers.image.description="Hypervel components test image (PHP ${PHP_VERSION}, Swoole ${SWOOLE_REF})"
LABEL org.hypervel.swoole.ref="${SWOOLE_REF}"

RUN set -eux; \
    curl \
        --connect-timeout 15 \
        --fail \
        --location \
        --retry 5 \
        --retry-all-errors \
        --retry-max-time 180 \
        --show-error \
        "https://github.com/swoole/swoole-src/archive/${SWOOLE_REF}.tar.gz" \
        --output /tmp/swoole-src.tar.gz; \
    mkdir -p /usr/src/swoole-src; \
    tar -xzf /tmp/swoole-src.tar.gz --strip-components=1 -C /usr/src/swoole-src; \
    rm /tmp/swoole-src.tar.gz; \
    # Official PHP images set CFLAGS but leave Autoconf's C++ default (-g -O2); match PHP_CFLAGS.
    export CXXFLAGS="${PHP_CFLAGS}"; \
    docker-php-ext-configure /usr/src/swoole-src \
        --enable-brotli \
        --enable-cares \
        --enable-mysqlnd \
        --enable-sockets \
        --enable-swoole-curl \
        --enable-swoole-ftp \
        --enable-swoole-pgsql \
        --enable-swoole-sqlite \
        --enable-zstd \
        --with-swoole-ssh2; \
    docker-php-ext-install -j"$(nproc)" /usr/src/swoole-src; \
    rm -rf /usr/src/swoole-src /tmp/pear; \
    docker-php-source delete; \
    strip --strip-all "$(php-config --extension-dir)"/*.so

RUN printf '%s\n' 'swoole.use_shortname=Off' > /usr/local/etc/php/conf.d/99-swoole-shortname.ini

# The development Composer root declares the FTP capability supplied by Swoole.
RUN php -r 'if (! function_exists("ftp_connect") || extension_loaded("ftp")) { fwrite(STDERR, "Swoole FTP support without the separate FTP extension is required for filesystem tests.\n"); exit(1); }'

# PostgreSQL tests exercise Hypervel's documented Swoole-only install without ext-pdo_pgsql.
RUN php -r 'if (! defined("SWOOLE_HOOK_PDO_PGSQL") || extension_loaded("pdo_pgsql")) { fwrite(STDERR, "Swoole PostgreSQL support without the separate pdo_pgsql extension is required for database tests.\n"); exit(1); }'

RUN set -eux; \
    test "$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')" = "${PHP_VERSION}"; \
    if [ "${SWOOLE_EXPECT_EXACT}" = "true" ]; then \
        test "$(php -r 'echo phpversion("swoole");')" = "${SWOOLE_VERSION}"; \
    else \
        php -r 'exit(version_compare((string) phpversion("swoole"), $argv[1], ">=") ? 0 : 1);' "${SWOOLE_VERSION}"; \
    fi; \
    php -r '$extensions = ["bcmath", "ctype", "curl", "dom", "excimer", "fast_uuid", "fastjson", "fileinfo", "filter", "gd", "gmp", "igbinary", "imagick", "intl", "mbstring", "openssl", "pcntl", "pdo", "pdo_mysql", "pdo_sqlite", "phpser", "posix", "protobuf", "redis", "session", "sockets", "sqlite3", "swoole", "tokenizer", "zlib"]; foreach ($extensions as $extension) { if (! extension_loaded($extension)) { fwrite(STDERR, "Missing required extension: {$extension}\n"); exit(1); } } foreach (["imagewebp", "imageavif", "ssh2_connect"] as $function) { if (! function_exists($function)) { fwrite(STDERR, "Missing required function: {$function}()\n"); exit(1); } } if ((SWOOLE_HOOK_ALL & SWOOLE_HOOK_NATIVE_CURL) === 0) { fwrite(STDERR, "Swoole native cURL support is required.\n"); exit(1); } if (! defined("SWOOLE_HOOK_PDO_SQLITE")) { fwrite(STDERR, "Swoole SQLite support is required.\n"); exit(1); } if (version_compare((string) phpversion("redis"), "6.3.0", "<")) { fwrite(STDERR, "Redis extension 6.3.0 or newer is required for full integration coverage.\n"); exit(1); } foreach (["Redis::SERIALIZER_IGBINARY", "Redis::COMPRESSION_LZF", "Redis::COMPRESSION_ZSTD", "Redis::COMPRESSION_LZ4"] as $constant) { if (! defined($constant)) { fwrite(STDERR, "Missing required Redis capability: {$constant}\n"); exit(1); } } if ((bool) ini_get("swoole.use_shortname")) { fwrite(STDERR, "Swoole short names must be disabled.\n"); exit(1); }'; \
    php -r '$ok = false; Swoole\Coroutine\run(function () use (&$ok): void { $channel = new Swoole\Coroutine\Channel(1); Swoole\Coroutine::create(function () use ($channel): void { Swoole\Coroutine::sleep(0.01); $channel->push(igbinary_unserialize(igbinary_serialize(["swoole" => 1]))); }); $ok = $channel->pop(10) === ["swoole" => 1]; }); if (! $ok) { fwrite(STDERR, "Swoole coroutine smoke test failed.\n"); exit(1); }'; \
    php -r "if (version_compare((string) phpversion('protobuf'), '${PROTOBUF_VERSION}', '<')) { fwrite(STDERR, 'protobuf extension ${PROTOBUF_VERSION} or newer is required for native OTLP coverage.' . PHP_EOL); exit(1); }"; \
    php -r 'foreach (["avif", "heic"] as $format) { $image = new Imagick; try { $image->newImage(1, 1, "white"); $image->setImageFormat($format); if ($image->getImageBlob() === "") { fwrite(STDERR, "Imagick produced an empty {$format} image.\n"); exit(1); } } finally { $image->clear(); $image->destroy(); } }'; \
    composer --version --no-ansi; \
    fswatch --version; \
    git --version; \
    ps --version; \
    mysql --version | grep MariaDB; \
    mysqldump --version | grep MariaDB; \
    mariadb --version; \
    mariadb-dump --version; \
    /opt/mysql/bin/mysql --version | grep 'MySQL Community Server'; \
    /opt/mysql/bin/mysqldump --version | grep 'MySQL Community Server'; \
    pg_dump --version; \
    sqlite3 --version
