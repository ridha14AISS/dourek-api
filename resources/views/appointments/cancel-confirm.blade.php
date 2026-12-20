<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تأكيد إلغاء الموعد — دورك</title>
    <style>
        * { box-sizing: border-box; font-family: system-ui, -apple-system, 'Segoe UI', Tahoma, Arial, sans-serif; }
        body { margin: 0; background: #f8fafc; color: #0f172a; display: flex; min-height: 100vh; align-items: center; justify-content: center; padding: 1.25rem; }
        .card { width: 100%; max-width: 460px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 1.75rem; box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.08); }
        .badge { display: inline-block; background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 0.78rem; font-weight: 700; padding: 0.25rem 0.75rem; border-radius: 999px; margin-bottom: 0.75rem; }
        h1 { margin: 0 0 0.75rem; font-size: 1.25rem; color: #0f172a; }
        p { margin: 0 0 1rem; font-size: 0.92rem; line-height: 1.65; color: #475569; }
        .details { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.9rem 1rem; margin-bottom: 1.25rem; font-size: 0.88rem; }
        .row { display: flex; justify-content: space-between; padding: 0.35rem 0; border-bottom: 1px dashed #e2e8f0; }
        .row:last-child { border-bottom: none; }
        .label { color: #64748b; }
        .value { font-weight: 700; color: #0f172a; }
        .btn-danger { width: 100%; background: #dc2626; color: #ffffff; border: none; border-radius: 10px; padding: 0.8rem 1rem; font-size: 0.95rem; font-weight: 700; cursor: pointer; transition: background 0.15s ease; }
        .btn-danger:hover { background: #b91c1c; }
        .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 0.9rem 1rem; border-radius: 10px; font-size: 0.9rem; font-weight: 600; }
        .alert-warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; padding: 0.9rem 1rem; border-radius: 10px; font-size: 0.9rem; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <span class="badge">منصة دورك — بلدية تيارت</span>
        <h1>تأكيد إلغاء الموعد</h1>

        <div class="details">
            <div class="row">
                <span class="label">رقم الوصل</span>
                <span class="value" dir="ltr">{{ $appointment->dossier?->receipt_number }}</span>
            </div>
            <div class="row">
                <span class="label">نوع الوثيقة</span>
                <span class="value">{{ $appointment->dossier?->document_type?->label() }}</span>
            </div>
            <div class="row">
                <span class="label">تاريخ الموعد</span>
                <span class="value" dir="ltr">{{ $appointment->timeSlot?->slot_date?->toDateString() }}</span>
            </div>
            <div class="row">
                <span class="label">التوقيت</span>
                <span class="value" dir="ltr">{{ substr((string) $appointment->timeSlot?->start_time, 0, 5) }} - {{ substr((string) $appointment->timeSlot?->end_time, 0, 5) }}</span>
            </div>
        </div>

        @if ($cancelled)
            <div class="alert-success">
                @if ($appointment->isPickup())
                    تم إلغاء موعد الاستلام. وثيقتك ما زالت جاهزة، ويمكنك حجز موعد استلام آخر من فضائك.
                @else
                    تم إلغاء الموعد وحذف الملف نهائيًا، وأُتيح المقعد للمواطنين المنتظرين.
                @endif
            </div>
            @if ($warned ?? false)
                <div class="alert-warn" style="margin-top: 0.75rem">
                    كان الإلغاء متأخرًا (قبل أقل من 24 ساعة من الموعد)، فسُجّل عليك إنذار. تجد تفاصيله في إشعاراتك على الموقع.
                </div>
            @endif
        @elseif ($canCancel)
            <p>
                اضغط على الزر أدناه لتأكيد إلغاء موعدك وإتاحة المقعد لمواطن آخر في قائمة الانتظار.
                @unless ($appointment->isPickup())
                    سيُحذف ملف الطلب نهائيًا، وتستطيع حجز موعد جديد متى شئت.
                @endunless
            </p>
            @if ($late ?? false)
                <div class="alert-warn" style="margin-bottom: 0.75rem">
                    تنبيه: موعدك بعد أقل من 24 ساعة، فإلغاؤه الآن يُسجَّل عليك <strong>إنذارًا</strong>.
                    ثلاثة إنذارات (مع حالات الغياب) خلال 6 أشهر تمنع الحجز 14 يومًا.
                </div>
            @endif
            <form method="POST" action="{{ $actionUrl }}">
                <button type="submit" class="btn-danger">تأكيد إلغاء الموعد</button>
            </form>
        @else
            <div class="alert-warn">
                هذا الموعد لم يعد قابلًا للإلغاء (ألغي مسبقًا أو حان وقته).
            </div>
        @endif
    </div>
</body>
</html>
