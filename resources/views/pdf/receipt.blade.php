<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        body {
            font-family: cairo;
            font-size: 11pt;
            color: #1e293b;
            line-height: 1.55;
            margin: 0;
            padding: 0;
        }
        .ticket {
            border: 1.5px solid #0F6E4C;
            border-radius: 12px;
            overflow: hidden;
            background-color: #ffffff;
        }

        /* الرأس */
        .top-banner {
            background-color: #17352B;
            color: #ffffff;
            padding: 12px 16px 10px 16px;
            border-bottom: 3px solid #E5383B;
        }
        .banner-table { width: 100%; border-collapse: collapse; }
        .republic {
            font-size: 8.5pt;
            color: #a7f3d0;
            margin-bottom: 2px;
        }
        .brand-title {
            font-size: 17pt;
            font-weight: bold;
            color: #ffffff;
            line-height: 1.3;
        }
        .brand-subtitle {
            font-size: 9pt;
            color: #d1fae5;
            margin-top: 2px;
        }

        /* رقم الوصل */
        .receipt-strip {
            background-color: #ecfdf5;
            border-bottom: 1px dashed #6ee7b7;
            padding: 10px 16px;
        }
        .strip-table { width: 100%; border-collapse: collapse; }
        .strip-label {
            font-size: 9pt;
            color: #0F6E4C;
            font-weight: 600;
        }
        .strip-number {
            font-size: 17pt;
            font-weight: bold;
            color: #17352B;
            letter-spacing: 0.6px;
            line-height: 1.3;
        }
        table.badge { border-collapse: collapse; }
        table.badge td {
            background-color: #0F6E4C;
            color: #ffffff;
            font-size: 9.5pt;
            font-weight: bold;
            padding: 3px 12px;
            border-radius: 14px;
            line-height: 1.4;
            white-space: nowrap;
        }

        .content { padding: 12px 16px 8px 16px; }

        .section-title {
            font-size: 10pt;
            font-weight: bold;
            color: #17352B;
            border-right: 3px solid #0F6E4C;
            padding-right: 8px;
            margin: 2px 0 8px 0;
            line-height: 1.3;
        }

        /* صفوف البيانات */
        table.info {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }
        table.info td {
            padding: 7px 8px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 11pt;
            vertical-align: middle;
        }
        table.info tr:last-child td { border-bottom: none; }
        table.info td.label {
            width: 36%;
            color: #475569;
            font-size: 10pt;
        }
        table.info td.value {
            font-weight: bold;
            color: #0f172a;
        }
        .nin {
            font-size: 14pt;
            font-weight: bold;
            letter-spacing: 1.2px;
            color: #0f172a;
        }

        /* الموعد */
        .appointment-box {
            background-color: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-right: 5px solid #0F6E4C;
            border-radius: 8px;
            padding: 10px 12px;
            margin-bottom: 12px;
        }
        .appointment-table { width: 100%; border-collapse: collapse; }
        .appointment-table td {
            width: 50%;
            padding: 2px 6px;
            vertical-align: top;
        }
        .appointment-table td.sep { border-right: 1px solid #bbf7d0; }
        .appt-label {
            font-size: 9pt;
            color: #475569;
            font-weight: 600;
        }
        .appt-val {
            font-size: 16pt;
            font-weight: bold;
            color: #0F6E4C;
            line-height: 1.3;
        }
        .appt-sub {
            font-size: 9.5pt;
            color: #166534;
        }

        /* QR */
        .qr-section {
            text-align: center;
            background-color: #ffffff;
            border: 1px dashed #94a3b8;
            border-radius: 10px;
            padding: 10px 8px 8px 8px;
            margin-bottom: 12px;
        }
        .qr-caption {
            font-size: 9.5pt;
            color: #334155;
            margin-top: 6px;
        }

        .instructions {
            background-color: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 8px;
            padding: 9px 12px;
            font-size: 9.5pt;
            color: #78350f;
            line-height: 1.7;
        }
        .instructions strong { color: #92400e; }

        .footer {
            text-align: center;
            font-size: 8.5pt;
            color: #64748b;
            padding: 7px 12px 9px 12px;
            border-top: 1px solid #e2e8f0;
        }
    </style>
</head>
<body>
    <div class="ticket">
        <div class="top-banner">
            <table class="banner-table">
                <tr>
                    <td style="vertical-align: middle;">
                        <div class="republic">الجمهورية الجزائرية الديمقراطية الشعبية</div>
                        <div class="brand-title">{{ $isPickup ? 'وصل موعد استلام وثيقة' : 'وصل موعد بيومتري' }}</div>
                        <div class="brand-subtitle">دورك · مصلحة الوثائق البيومترية بالبلدية</div>
                    </td>
                    <td style="width: 56px; text-align: left; vertical-align: middle;">
                        <img
                            src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxNjAgMTYwIiB3aWR0aD0iNTEyIiBoZWlnaHQ9IjUxMiI+CiAgPHRpdGxlPkRvdXJlazwvdGl0bGU+CiAgPHJlY3Qgd2lkdGg9IjE2MCIgaGVpZ2h0PSIxNjAiIHJ4PSIzNiIgZmlsbD0iIzBGNkU0QyIvPgogIDxwYXRoIGQ9Ik02NCA4NEExNiAxNiAwIDAgMSA5NiA4NE00OCA4NEEzMiAzMiAwIDAgMSAxMTIgODRNMzIgODRBNDggNDggMCAwIDEgMTI4IDg0IiBmaWxsPSJub25lIiBzdHJva2U9IiNGRkYiIHN0cm9rZS13aWR0aD0iNiIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIi8+CiAgPGNpcmNsZSBjeD0iODAiIGN5PSI4NCIgcj0iNiIgZmlsbD0iI0U1MzgzQiIvPgogIDxsaW5lIHgxPSIyNCIgeTE9IjEwNiIgeDI9IjEzNiIgeTI9IjEwNiIgc3Ryb2tlPSIjRkZGIiBzdHJva2Utb3BhY2l0eT0iLjU1IiBzdHJva2Utd2lkdGg9IjIuNSIgc3Ryb2tlLWRhc2hhcnJheT0iNCA2Ii8+CiAgPHBhdGggZD0iTTU4IDEyNEw3MiAxMzdMMTAyIDExMyIgZmlsbD0ibm9uZSIgc3Ryb2tlPSIjRkZGIiBzdHJva2Utd2lkdGg9IjYiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIvPgo8L3N2Zz4K"
                            width="48"
                            height="48"
                            alt="Dourek"
                        />
                    </td>
                </tr>
            </table>
        </div>

        <div class="receipt-strip">
            <table class="strip-table">
                <tr>
                    <td>
                        <div class="strip-label">رقم الوصل المرجعي</div>
                        <div class="strip-number"><span dir="ltr">{{ $receiptNumber }}</span></div>
                    </td>
                    <td style="width: 90px; vertical-align: middle;">
                        <table class="badge" align="left"><tr><td>موعد مؤكّد</td></tr></table>
                    </td>
                </tr>
            </table>
        </div>

        <div class="content">
            <div class="section-title">بيانات المواطن والملف</div>
            <table class="info">
                <tr>
                    <td class="label">الاسم واللقب</td>
                    <td class="value">{{ $citizenName }}</td>
                </tr>
                @if(!empty($nin))
                <tr>
                    <td class="label">رقم التعريف الوطني</td>
                    <td class="value"><span class="nin" dir="ltr">{{ $ninGrouped }}</span></td>
                </tr>
                @endif
                <tr>
                    <td class="label">نوع الوثيقة</td>
                    <td class="value">{{ $documentType }}@if(!empty($reason)) · {{ $reason }}@endif</td>
                </tr>
            </table>

            <div class="section-title">{{ $isPickup ? 'موعد استلام الوثيقة' : 'موعد إيداع الملف' }}</div>
            <div class="appointment-box">
                <table class="appointment-table">
                    <tr>
                        <td class="sep">
                            <div class="appt-label">التاريخ</div>
                            <div class="appt-val"><span dir="ltr">{{ $date }}</span></div>
                            @if(!empty($dayName))<div class="appt-sub">يوم {{ $dayName }}</div>@endif
                        </td>
                        <td>
                            <div class="appt-label">الوقت</div>
                            <div class="appt-val"><span dir="ltr">{{ $time }}@if(!empty($endTime)) – {{ $endTime }}@endif</span></div>
                            <div class="appt-sub">يرجى الحضور قبل الموعد بعشر دقائق</div>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="qr-section">
                <barcode code="{{ $qrToken }}" type="QR" class="barcode" size="1.3" error="M" disableborder="1" />
                <div class="qr-caption">قدّم هذا الرمز للعون عند الشباك لتسجيل حضورك</div>
            </div>

            <div class="instructions">
                <strong>توجيهات هامة:</strong>
                @if($isPickup)
                    احضر في الموعد المحدد ومعك هذا الوصل (مطبوعًا أو على الهاتف) وبطاقة تعريفك لاستلام وثيقتك.
                @else
                    احضر في الموعد المحدد ومعك هذا الوصل (مطبوعًا أو على الهاتف) والوثائق التالية:
                    {{ implode('، ', $requiredDocuments) }}.
                @endif
                يمكنك إلغاء الموعد أو تأجيله قبل 24 ساعة على الأقل من بدايته.
            </div>
        </div>

        <div class="footer">
            وثيقة مستخرجة إلكترونيًا عبر منصة «دورك» (Dourek)@if(!empty($issuedAt)) — بتاريخ <span dir="ltr">{{ $issuedAt }}</span>@endif
        </div>
    </div>
</body>
</html>
