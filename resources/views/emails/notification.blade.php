<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#f1f5f4;font-family:Tahoma,Arial,sans-serif;direction:rtl;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f4;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #d7e5de;">
                    <tr>
                        <td style="background:#0F6E4C;border-bottom:3px solid #d4a017;padding:16px 24px;color:#ffffff;text-align:right;">
                            <div style="font-size:18px;font-weight:bold;">دورك</div>
                            <div style="font-size:12px;color:#cdeee0;">مصلحة الوثائق البيومترية بالبلدية</div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px;text-align:right;color:#17352B;">
                            @if ($name !== '')
                                <p style="margin:0 0 12px;font-size:14px;">مرحبًا {{ $name }}،</p>
                            @endif
                            <h1 style="margin:0 0 10px;font-size:18px;color:#0F6E4C;">{{ $title }}</h1>
                            <p style="margin:0 0 20px;font-size:15px;line-height:1.8;color:#334155;">{{ $body }}</p>
                            <a href="{{ $url }}" style="display:inline-block;background:#0F6E4C;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;padding:12px 22px;border-radius:10px;">افتح دورك</a>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:14px 24px;background:#f8faf9;border-top:1px solid #e2ece7;font-size:11px;line-height:1.7;color:#64748b;text-align:right;">
                            وصلتك هذه الرسالة لأنك أضفت بريدك في حسابك على «دورك». لإيقافها احذف بريدك من «فضائي» ← «بياناتي».
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
