# =============================================================================
# Stage 1: Frontend Assets
# =============================================================================
FROM node:26.15.1-alpine AS frontend

WORKDIR /build

COPY package.json package-lock.json ./
RUN npm ci

COPY vite.config.mjs ./
COPY resources/ ./resources/
# Tailwind reads app/ too: some badge colours are named there.
COPY app/ ./app/

RUN npm run build

# =============================================================================
# Stage 2: PHP Dependencies
# =============================================================================
FROM composer:2.11.4 AS vendor

WORKDIR /build

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs

COPY . .
RUN composer dump-autoload --optimize --no-dev --no-scripts

# =============================================================================
# Stage 3: MySQL client
# =============================================================================
# Debian's default-mysql-client is MariaDB's. Its mysqldump writes values for
# generated columns, which MySQL refuses, so the nightly backup did not restore.
# This client was tested with MySQL 8.0 and 9.7 servers. The deploy workflow
# restores a dump made by the built image before every release
# (scripts/check-image-backup.sh).
FROM mysql:8.4.13 AS mysql-client

# =============================================================================
# Stage 4: Production Image
# =============================================================================
FROM php:8.5.14-fpm-bookworm

LABEL maintainer="Crockenhill Baptist Church"

WORKDIR /var/www/html

ENV DEBIAN_FRONTEND=noninteractive
ENV TZ=Europe/London

# System packages and PHP extensions
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        curl ca-certificates zip unzip \
        supervisor nginx ffmpeg libncurses6 \
        python3 python3-pip \
        $PHPIZE_DEPS build-essential python3-dev \
        libcurl4-openssl-dev libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
        libonig-dev libpng-dev libsqlite3-dev libwebp-dev libxml2-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath curl exif gd intl mbstring mysqli pcntl \
        pdo_mysql pdo_sqlite soap sockets zip \
    # Build tools required for resemblyzer's native extension (webrtcvad)
    # Debian's pip (23.0.1) compares a requested name against the wheel's
    # metadata Name without PEP 503 normalisation, so it rejects every wheel
    # published as typing_extensions when asked for typing-extensions, falls
    # back to the sdist, and then needs a build backend the CPU-only index does
    # not carry. Current pip normalises and takes the wheel.
    && pip3 install --no-cache-dir --break-system-packages --upgrade pip \
    # Speaker identification and audio classification runtime dependencies.
    # Install PyTorch from the CPU-only wheel index first; default Linux wheels
    # include multi-GB CUDA libraries that are not needed on the production
    # server. torchaudio comes from the same index so its build matches torch.
    && pip3 install --no-cache-dir --break-system-packages \
        --index-url https://download.pytorch.org/whl/cpu \
        torch==2.15.0 torchaudio==2.11.1 \
    && pip3 install --no-cache-dir --break-system-packages resemblyzer transformers==5.17.0 demucs==4.0.1 speechbrain==1.1.2 \
    && ! python3 -m pip freeze | grep -E '^nvidia-' \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS build-essential python3-dev \
    # Cleanup
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Speech denoiser: the DeepFilterNet CLI, MIT OR Apache-2.0 (audio-only plan §12.3, B21). Upstream release
# v0.5.6 publishes no checksums or signatures, so each architecture's artifact is pinned by the sha256 taken
# when it was fetched from the release (2026-11-19). The aarch64 artifact is byte-identical to the binary
# heard in listening rounds 1–5. An architecture without a pinned artifact fails the build.
ARG TARGETARCH
RUN set -eu; \
    arch="${TARGETARCH:-$(dpkg --print-architecture)}"; \
    case "$arch" in \
        amd64) asset=x86_64-unknown-linux-musl; sha256=70775e251eee44c0f2451a1e833326cf8bcbbe304d3e7cd12851e6fce72ef7da ;; \
        arm64) asset=aarch64-unknown-linux-gnu; sha256=14e02a1c0028f3ca0bdf83b62b3336e56ba0556894ef295a95e8573f06557166 ;; \
        *) echo "No pinned deep-filter artifact for $arch" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /usr/local/bin/deep-filter "https://github.com/Rikorose/DeepFilterNet/releases/download/v0.5.6/deep-filter-0.5.6-$asset"; \
    echo "$sha256  /usr/local/bin/deep-filter" | sha256sum -c -; \
    chmod 0755 /usr/local/bin/deep-filter; \
    /usr/local/bin/deep-filter --version

# Audio classifier weights (scripts/classify_audio.py), baked at the revision
# the script pins so production never fetches a model at runtime.
ENV HF_HOME=/opt/huggingface
RUN python3 -c "from huggingface_hub import snapshot_download; snapshot_download('MIT/ast-finetuned-audioset-10-10-0.4593', revision='f826b80d28226b62986cc218e5cec390b1096902', allow_patterns=['config.json', 'preprocessor_config.json', 'model.safetensors'])" \
    && chmod -R a+rX /opt/huggingface
ENV HF_HUB_OFFLINE=1

# Vocal separation weights (scripts/separate_song_end.py, htdemucs), baked so no run fetches them.
ENV TORCH_HOME=/opt/torch
RUN python3 -c "from demucs.pretrained import get_model; get_model('htdemucs')" \
    && chmod -R a+rX /opt/torch

# Speaker embedding weights (scripts/extract_ecapa_embedding.py), at the revision
# EcapaSpeakerIdentificationService::MODEL_VERSION names. The warm load creates the
# one link file speechbrain expects, so runs load read-only and offline.
ENV SPEAKER_ECAPA_MODEL_DIR=/opt/speechbrain/spkrec-ecapa-voxceleb
RUN HF_HUB_OFFLINE=0 python3 -c "from huggingface_hub import snapshot_download; snapshot_download('speechbrain/spkrec-ecapa-voxceleb', revision='0f99f2d0ebe89ac095bcc5903c4dd8f72b367286', local_dir='$SPEAKER_ECAPA_MODEL_DIR', allow_patterns=['hyperparams.yaml', 'embedding_model.ckpt', 'mean_var_norm_emb.ckpt', 'classifier.ckpt', 'label_encoder.txt'])" \
    && rm -rf "$SPEAKER_ECAPA_MODEL_DIR/.cache" \
    && python3 -c "from speechbrain.inference.speaker import EncoderClassifier; d='$SPEAKER_ECAPA_MODEL_DIR'; EncoderClassifier.from_hparams(source=d, savedir=d, overrides={'pretrained_path': d}, run_opts={'device': 'cpu'})" \
    && chmod -R a+rX /opt/speechbrain

# MySQL's own client: mysqldump for the nightly backup, and mysql, which Artisan
# uses to load the schema dump into an empty database. libncurses6, installed
# above, is the one library they need that the base image lacks. A 9.x client keeps
# mysql_native_password in a plugin file, to be copied too if an account still uses it.
COPY --from=mysql-client /usr/bin/mysql /usr/bin/mysqldump /usr/local/bin/
RUN mysql --version && mysqldump --version

# Application user
RUN if getent passwd ubuntu; then userdel -r ubuntu; fi \
    && if getent group ubuntu; then groupdel ubuntu; fi \
    && groupadd --gid 1000 www \
    && useradd --uid 1000 --gid 1000 -m www

# Copy built assets from previous stages
COPY --from=vendor /build/vendor ./vendor
COPY --from=frontend /build/public/build ./public/build

# Copy application code
COPY --chown=www:www . .

# Configuration files
COPY docker/production/nginx.conf /etc/nginx/nginx.conf
COPY docker/production/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/production/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/production/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/production/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Directories and permissions
RUN mkdir -p /run/php /var/log/supervisor \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    # Creating these here means each matching named volume is seeded with
    # www:www ownership rather than being created root-owned by Docker.
    #
    # storage/app/livestream holds the original uploaded recordings
    # (livestream/temp/{uuid}.ext, written by VideoStorageService), which are NOT
    # moving to Spaces. Note that storage/app/temp being mounted does not cover
    # these: the upload alone lives under livestream/, so without this directory
    # plus its named volume every source recording is destroyed on deploy —
    # losing in-flight processing runs and any chance of re-deriving a lost
    # derived asset.
    && mkdir -p storage/app/livewire-tmp storage/app/temp storage/app/public storage/app/livestream \
    && chown -R www:www storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache \
    # Parent first: install gives the owner and mode only to the folders it is named,
    # and a release migrates in a container that never runs entrypoint.sh.
    && install -d -m 700 -o www -g www storage/app/private storage/app/private/historic-quarantine

# Clear bootstrap cache (may contain development-only references)
RUN rm -f bootstrap/cache/*.php

# Create storage symlink (public/storage -> storage/app/public)
RUN php artisan storage:link

# Remove default nginx config
RUN rm -f /etc/nginx/sites-enabled/default

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --retries=3 \
    CMD curl -fsS http://localhost/up || exit 1

CMD ["/usr/local/bin/entrypoint.sh"]
