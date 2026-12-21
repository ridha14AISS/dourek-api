# dourek-api

واجهة API لمنصة «دورك» لحجز مواعيد الوثائق البيومترية في البلدية (Laravel 13، PHP 8.3+، MySQL/TiDB).
الواجهة الأمامية في المستودع `dourek-web`.

## التشغيل محليًا

```bash
composer setup          # تثبيت، .env، مفتاح التطبيق، الترحيلات
php artisan serve       # http://127.0.0.1:8000/api
php artisan schedule:work   # الغياب، التذكيرات، الجهوزية التلقائية بعد 15 يومًا
```

## الاختبارات

```bash
php artisan test        # قاعدة MySQL محلية dourek_test (انظر phpunit.xml)
```

## متغيرات بيئة مهمة

| المتغير | الغرض |
|---|---|
| `FRONTEND_URL` | عنوان الواجهة (CORS) |
| `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` | إشعارات الهاتف (Web Push): `php artisan webpush:vapid --show` مرة واحدة |
| `DOCUMENT_READY_AFTER_DAYS` | الجهوزية التلقائية بعد الإيداع (15 افتراضيًا) |
| `LATE_CANCEL_HOURS` | إلغاء الإيداع قبل أقل من هذه المدة = إنذار (24 افتراضيًا) |
| `QUEUE_CONNECTION` | طابور المهام (`database` في الإنتاج) |

## النشر

`Dockerfile` (php:8.4-apache + Supervisor: Apache، المجدول، عامل الطابور). الترحيلات تُنفَّذ عند الإقلاع.

## التوثيق

- `docs/uml.md` و`docs/uml.pdf`: مخططات النظام.
- `docs/activity-log.md`: سجل نشاط الأعوان.

وضع العرض التجريبي (قاعدة `dourek_demo` منفصلة): `php artisan demo:reset --env=demo`.
