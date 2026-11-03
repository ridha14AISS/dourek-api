FROM php:8.4-apache

# تثبيت مكتبات النظام والإضافات اللازمة لـ Laravel و mPDF و Supervisor لمراقبة العمليات الخلفية
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    supervisor \
    ca-certificates \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libzip-dev \
    libonig-dev \
    libxml2-dev \
    libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip \
        intl \
        opcache \
    && a2enmod rewrite headers \
    && mkdir -p /var/log/supervisor /var/run \
    && rm -rf /var/lib/apt/lists/*

# نسخ Composer الرسمي
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# توجيه Apache إلى مجلد public الخاص بـ Laravel
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# رفع حد حجم الملفات المرفوعة في PHP ليتوافق مع رفع الوثائق (حتى 10MB)
RUN echo "upload_max_filesize = 10M\npost_max_size = 12M\nmemory_limit = 256M" > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html

# تثبيت الاعتماديات أولًا للاستفادة من Docker Cache
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

# نسخ كامل المشروع
COPY . .

# إكمال بناء الـ autoloader وتجهيز مجلدات التخزين والصلاحيات
RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/app/private/dossiers \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# نسخ إعدادات Supervisor وسكربت بدء التشغيل (مع إزالة أي محارف CRLF قادمة من Windows)
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /etc/supervisor/conf.d/supervisord.conf /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
