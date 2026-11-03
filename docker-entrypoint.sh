#!/bin/sh
set -e

# ضبط منفذ Apache ليطابق متغير PORT الذي يمرّره Render (أو 8080 افتراضيًا)
PORT="${PORT:-8080}"
sed -ri "s/Listen [0-9]+/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# ضمان صلاحيات الكتابة لمجلدات التخزين والكاش
mkdir -p storage/app/private/dossiers \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# مسح أي كاش قديم ثم تشغيل الترحيلات
php artisan config:clear
php artisan migrate --force

# بذر البيانات الأولية (حساب المدير والعون والفترات) عند تفعيل SEED_ON_BOOT=true
if [ "${SEED_ON_BOOT:-true}" = "true" ]; then
    php artisan db:seed --force
fi

# تشغيل المجدول وعامل الطابور في الخلفية لضمان تنفيذ EF17 والتذكيرات والإشعارات تلقائيًا
php artisan schedule:work >> storage/logs/scheduler.log 2>&1 &
php artisan queue:work --sleep=3 --tries=3 --timeout=60 >> storage/logs/worker.log 2>&1 &

exec apache2-foreground
