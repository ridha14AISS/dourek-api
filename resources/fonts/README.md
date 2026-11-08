# خطوط وصل الموعد (PDF)

`Cairo-Regular.ttf` و`Cairo-Bold.ttf` من خط «القاهرة» (رخصة SIL OFL، انظر `OFL-Cairo.txt`)، وهو الخط نفسه المستعمل في الواجهة.

حُذف منهما جدول `GPOS` لأن mpdf لا يدعم `MarkGlyphSets` فيه ويرمي استثناءً. تشكيل الحروف العربية في `GSUB` ولم يُمسّ.

عند تبديل ملف خط، احذف ذاكرة mpdf المؤقتة `storage/app/mpdf` وإلا استُعملت بيانات الخط القديم وظهرت تحذيرات «Uninitialized string offset».
