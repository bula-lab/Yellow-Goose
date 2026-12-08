FROM debian:trixie-slim AS base
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates php8.4-cli php8.4-mbstring php8.4-sqlite3 php8.4-mysql \
    && rm -rf /var/lib/apt/lists/*

FROM base AS extension
# OpenSwoole v26.11.1
ARG OPENSWOOLE_COMMIT=17d1810bfd2798bba37eb8a24e623d7f85f7a63c
RUN apt-get update && apt-get install -y --no-install-recommends git php8.4-dev build-essential \
    && git init /tmp/openswoole && cd /tmp/openswoole \
    && git remote add origin https://github.com/openswoole/ext-openswoole.git \
    && git fetch --depth 1 origin "$OPENSWOOLE_COMMIT" && git checkout --detach FETCH_HEAD \
    && test "$(git rev-parse HEAD)" = "$OPENSWOOLE_COMMIT" \
    && phpize && ./configure --enable-openswoole && make -j2 \
    && cp modules/openswoole.so /tmp/openswoole.so

FROM base AS runtime
COPY --from=extension /tmp/openswoole.so /usr/lib/php/20240924/openswoole.so
RUN echo 'extension=openswoole.so' > /etc/php/8.4/mods-available/openswoole.ini \
    && phpenmod openswoole && php -r 'exit(phpversion("openswoole") === "26.11.1" ? 0 : 1);' \
    && ! command -v node
WORKDIR /app

FROM runtime AS test
RUN apt-get update && apt-get install -y --no-install-recommends composer unzip python3-websockets \
    && rm -rf /var/lib/apt/lists/*
