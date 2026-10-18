# 第 1 批 CLI 測試用映像，不用於正式部署（正式 Dockerfile 於階段三另行提出）
FROM php:8.3.35-cli
RUN docker-php-ext-install pdo_mysql \
 && apt-get update \
 && apt-get install -y --no-install-recommends unzip \
 && rm -rf /var/lib/apt/lists/*
