# 婚禮系統執行映像（階段三）。本機與 Render 共用同一份。
# 2026-10-22（S1）：PHP 8.3.35 → 8.3.36，修補 PHP2Shell（CVE-2026-109618、CVE-2026-109619）
# 2026-10-23（W1）：加裝 intl，婚禮資料頁用來依婚禮日期自動換算農曆
# 2026-12-18：PHP 8.3.36 → 8.3.38，含 8.3.37（安全版）與 12/17 安全更新（15 項 CVE，含 CVE-2026-151070、CVE-2026-151113、CVE-2026-150630）
# 機密一律不寫入映像：執行時由環境變數（Render Environment／本機 --env-file）提供。
FROM php:8.3.38-apache AS base
RUN apt-get update \
 && apt-get install -y --no-install-recommends libzip-dev libicu-dev \
 && docker-php-ext-install pdo_mysql zip intl \
 && rm -rf /var/lib/apt/lists/*

# 依 composer.lock 安裝相依套件（使用與執行階段相同的 PHP 8.3，不略過平台檢查）
FROM base AS vendor
COPY --from=composer:2.10.3 /usr/bin/composer /usr/bin/composer
WORKDIR /build
COPY composer.json composer.lock ./
RUN --mount=type=secret,id=composer_ca \
    if [ -s /run/secrets/composer_ca ]; then export COMPOSER_CAFILE=/run/secrets/composer_ca; fi \
 && composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
 && composer check-platform-reqs --no-dev

FROM base
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3-venv \
 && python3 -m venv /opt/gallery-venv \
 && rm -rf /var/lib/apt/lists/*
RUN --mount=type=secret,id=composer_ca \
    if [ -s /run/secrets/composer_ca ]; then export PIP_CERT=/run/secrets/composer_ca; fi \
 && /opt/gallery-venv/bin/pip install --no-cache-dir Pillow==12.0.0
COPY docker/gallery/gallery_common.py docker/gallery/process_photo.py /opt/wedding-tools/docker/gallery/
ENV PORT=8080 \
    SESSION_COOKIE_SECURE=1
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini
COPY deploy/php.ini /usr/local/etc/php/conf.d/zz-wedding.ini
COPY deploy/apache-wedding.conf /etc/apache2/conf-available/wedding.conf
RUN a2enconf wedding \
 && sed -i 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
 && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
 && sed -i 's|<VirtualHost \*:${PORT}>|&\n\t# 本站對外網址（ServerName／UseCanonicalName），由 wedding-entrypoint 啟動時依 APP_ORIGIN 產生\n\tIncludeOptional /etc/apache2/wedding-origin.conf|' /etc/apache2/sites-available/000-default.conf \
 && grep -q 'IncludeOptional /etc/apache2/wedding-origin.conf' /etc/apache2/sites-available/000-default.conf \
 && sed -i 's|^\(\s*IncludeOptional /etc/apache2/wedding-origin.conf\)$|\1\n\t# 測試期間密碼鎖（D1），由 wedding-entrypoint 依 SITE_LOCK_HTPASSWD 產生；未設定時不存在\n\tIncludeOptional /etc/apache2/wedding-lock.conf|' /etc/apache2/sites-available/000-default.conf \
 && grep -q 'IncludeOptional /etc/apache2/wedding-lock.conf' /etc/apache2/sites-available/000-default.conf \
 && apache2ctl -M 2>/dev/null | grep -q 'auth_basic_module' \
 && apache2ctl -M 2>/dev/null | grep -q 'authn_file_module' \
 && apache2ctl -M 2>/dev/null | grep -q 'authz_user_module' \
 && sed -i 's|^\(\s*CustomLog .*\) combined$|\1 wedding_access|' /etc/apache2/sites-available/000-default.conf \
 && grep -q 'CustomLog .* wedding_access$' /etc/apache2/sites-available/000-default.conf \
 && ! grep -q 'CustomLog .* combined$' /etc/apache2/sites-available/000-default.conf \
 && apache2ctl -t
COPY deploy/entrypoint.sh /usr/local/bin/wedding-entrypoint
RUN chmod 755 /usr/local/bin/wedding-entrypoint

# 明確列出部署內容，不使用 COPY . .
WORKDIR /var/www/html/wedding
COPY --from=vendor /build/vendor ./vendor
COPY index.php login.php logout.php register.php edit.php password.php first_setup.php rsvp-form.php rsvp_submit.php \
     checkin_lookup.php checkin_lookup_submit.php healthz.php manifest.json sw.js ./
COPY api/ ./api/
COPY assets/ ./assets/
COPY includes/ ./includes/
COPY pages/ ./pages/
COPY gallery/ ./gallery/
COPY bin/ ./bin/
# 程式檔屬 root、網站帳號（www-data）唯讀；Session 存於 /tmp（方案一）
RUN chown -R root:root /var/www/html/wedding \
 && find /var/www/html/wedding -type d -exec chmod 755 {} + \
 && find /var/www/html/wedding -type f -exec chmod 644 {} +

EXPOSE 8080
ENTRYPOINT ["wedding-entrypoint"]
CMD ["apache2-foreground"]
