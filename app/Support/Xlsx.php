<?php

namespace App\Support;

use DateTimeInterface;

/**
 * مولّد ملفات Excel (.xlsx) بلا مكتبات خارجية ولا امتداد zip: ورقة واحدة منسّقة تدعم العربية.
 *
 * - الورقة من اليمين لليسار، وصف العناوين مجمَّد ومعه فلتر.
 * - النصوص تُحفظ كنصوص صرفة (inlineStr) فلا يمكن أن تُفسَّر كصيغ (لا حقن صيغ).
 * - ملف xlsx هو أرشيف zip: نكتبه بطريقة «التخزين» دون ضغط، وهي مقبولة في Excel وLibreOffice.
 *
 * الاستعمال:
 *   $x = new Xlsx('الملخص');
 *   $x->columns([20, 12, 12]);
 *   $x->row([['العنوان', 'title']]);
 *   $x->row(['العون', 'الصفة'], 'header');
 *   $x->row([['محمد', 'text'], [5, 'int']]);
 *   $bytes = $x->build();
 */
final class Xlsx
{
    /** مفتاح النمط => رقم الصيغة في styles.xml (والنسخة المخططة بلون خفيف = +offset) */
    private const STYLES = [
        'default' => 0, 'title' => 1, 'subtitle' => 2, 'header' => 3,
        'text' => 4, 'center' => 5, 'int' => 6, 'pct' => 7, 'date' => 8, 'time' => 9,
        'total_label' => 10, 'total_int' => 11, 'total_pct' => 12,
    ];

    /** الأنماط التي لها نسخة مخططة (zebra) */
    private const ZEBRA = ['text' => 13, 'center' => 14, 'int' => 15, 'pct' => 16, 'date' => 17, 'time' => 18];

    private array $columns = [];
    private array $rows = [];
    private int $freezeRow = 0;
    private ?array $filter = null; // [headerRow, firstCol, lastCol, lastRow]
    private int $maxCol = 1;

    public function __construct(private string $sheetName = 'Sheet1') {}

    /** @param float[] $widths عرض الأعمدة بوحدة Excel (عدد الأحرف تقريبًا) */
    public function columns(array $widths): self
    {
        $this->columns = $widths;

        return $this;
    }

    /**
     * يضيف صفًا. كل خلية: قيمة، أو [قيمة، نمط]. $default هو النمط الافتراضي للخلايا بلا نمط.
     * القيم: نص، رقم، DateTimeInterface (يُحوَّل إلى تاريخ/وقت Excel حسب النمط date/time)، أو null (خلية فارغة منسّقة).
     *
     * @return int رقم الصف (يبدأ من 1)
     */
    public function row(array $cells, string $default = 'text', bool $zebra = false, ?float $height = null): int
    {
        $this->rows[] = ['cells' => array_values($cells), 'default' => $default, 'zebra' => $zebra, 'height' => $height];
        $this->maxCol = max($this->maxCol, count($cells));

        return count($this->rows);
    }

    public function blankRow(): int
    {
        return $this->row([], 'default');
    }

    /** تجميد الصفوف حتى هذا الصف (يبقى ظاهرًا عند التمرير) */
    public function freezeThrough(int $row): self
    {
        $this->freezeRow = $row;

        return $this;
    }

    /** فلتر الأعمدة على صف العناوين حتى آخر صف بيانات (بدون سطر المجاميع والملاحظات) */
    public function autoFilter(int $headerRow, int $firstCol, int $lastCol, int $lastRow): self
    {
        $this->filter = [$headerRow, $firstCol, $lastCol, max($headerRow, $lastRow)];

        return $this;
    }

    public function build(): string
    {
        return self::zip([
            '[Content_Types].xml'        => self::contentTypes(),
            '_rels/.rels'                => self::rootRels(),
            'xl/workbook.xml'            => $this->workbook(),
            'xl/_rels/workbook.xml.rels' => self::workbookRels(),
            'xl/styles.xml'              => self::styles(),
            'xl/worksheets/sheet1.xml'   => $this->sheet(),
        ]);
    }

    /* ====================================================================
     |  أجزاء الملف
     * ================================================================== */

    private function sheet(): string
    {
        $lastRow = max(1, count($this->rows));
        $lastCol = $this->maxCol;

        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $x .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $x .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
        $x .= '<dimension ref="A1:'.self::col($lastCol).$lastRow.'"/>';

        $pane = $this->freezeRow > 0
            ? '<pane ySplit="'.$this->freezeRow.'" topLeftCell="A'.($this->freezeRow + 1).'" activePane="bottomLeft" state="frozen"/>'
              .'<selection pane="bottomLeft" activeCell="A'.($this->freezeRow + 1).'" sqref="A'.($this->freezeRow + 1).'"/>'
            : '';
        $x .= '<sheetViews><sheetView rightToLeft="1" showGridLines="0" workbookViewId="0">'.$pane.'</sheetView></sheetViews>';
        $x .= '<sheetFormatPr defaultRowHeight="18"/>';

        if ($this->columns) {
            $x .= '<cols>';
            foreach ($this->columns as $i => $width) {
                $n = $i + 1;
                $x .= '<col min="'.$n.'" max="'.$n.'" width="'.$width.'" customWidth="1"/>';
            }
            $x .= '</cols>';
        }

        $x .= '<sheetData>';
        foreach ($this->rows as $i => $row) {
            $r = $i + 1;
            $attrs = $row['height'] ? ' ht="'.$row['height'].'" customHeight="1"' : '';
            $x .= '<row r="'.$r.'"'.$attrs.'>';

            foreach ($row['cells'] as $c => $cell) {
                $x .= $this->cell($c + 1, $r, $cell, $row['default'], $row['zebra']);
            }

            $x .= '</row>';
        }
        $x .= '</sheetData>';

        if ($this->filter) {
            [$headerRow, $first, $last, $filterEnd] = $this->filter;
            $x .= '<autoFilter ref="'.self::col($first).$headerRow.':'.self::col($last).$filterEnd.'"/>';
        }

        $x .= '<pageMargins left="0.4" right="0.4" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>';
        $x .= '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
        $x .= '</worksheet>';

        return $x;
    }

    private function cell(int $col, int $row, mixed $cell, string $default, bool $zebra): string
    {
        [$value, $style] = is_array($cell) ? [$cell[0] ?? null, $cell[1] ?? $default] : [$cell, $default];

        $id = self::STYLES[$style] ?? 0;
        if ($zebra && isset(self::ZEBRA[$style])) {
            $id = self::ZEBRA[$style];
        }

        $ref = self::col($col).$row;

        if ($value === null || $value === '') {
            return '<c r="'.$ref.'" s="'.$id.'"/>';
        }

        if ($value instanceof DateTimeInterface) {
            $value = $style === 'time' ? self::timeFraction($value) : self::dateSerial($value);
        }

        if (is_int($value) || is_float($value)) {
            return '<c r="'.$ref.'" s="'.$id.'"><v>'.$value.'</v></c>';
        }

        return '<c r="'.$ref.'" s="'.$id.'" t="inlineStr"><is><t xml:space="preserve">'.self::esc((string) $value).'</t></is></c>';
    }

    private function workbook(): string
    {
        $name = self::esc($this->safeName());
        $defined = '';

        if ($this->filter) {
            [$headerRow, $first, $last, $filterEnd] = $this->filter;
            $range = "'".str_replace("'", "''", $this->safeName())."'!\$".self::col($first).'$'.$headerRow.':$'.self::col($last).'$'.$filterEnd;
            $defined = '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">'.self::esc($range).'</definedName></definedNames>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="24000" windowHeight="12000"/></bookViews>'
            .'<sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets>'
            .$defined
            .'</workbook>';
    }

    /** اسم الورقة: حتى 31 حرفًا وبلا الرموز الممنوعة في Excel */
    private function safeName(): string
    {
        $name = preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', $this->sheetName) ?: 'Sheet1';

        return mb_substr(trim($name), 0, 31);
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    /** ألوان المشروع: أخضر 0F6E4C للعناوين، وأخضر فاتح للمجاميع، ورمادي خفيف للصفوف المخططة */
    private static function styles(): string
    {
        $border = '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right>'
            .'<top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>';

        $xf = function (int $numFmt, int $font, int $fill, int $border, string $align = '') {
            $a = $align !== '' ? '<alignment '.$align.'/>' : '';

            return '<xf numFmtId="'.$numFmt.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="'.$border.'" xfId="0"'
                .($numFmt ? ' applyNumberFormat="1"' : '').' applyFont="1" applyFill="1" applyBorder="1"'.($a ? ' applyAlignment="1">'.$a.'</xf>' : '/>');
        };

        $top = 'vertical="top" wrapText="1"';
        $mid = 'horizontal="center" vertical="top"';

        // fills: 0 لا شيء، 1 gray125 (إلزامي)، 2 أخضر، 3 أخضر فاتح، 4 رمادي خفيف
        $xfs = [
            0  => $xf(0, 0, 0, 0),
            1  => $xf(0, 2, 0, 0, 'vertical="center"'),                        // title
            2  => $xf(0, 3, 0, 0, 'vertical="center"'),                        // subtitle
            3  => $xf(0, 1, 2, 1, 'horizontal="center" vertical="center" wrapText="1"'), // header
            4  => $xf(0, 0, 0, 1, $top),                                       // text
            5  => $xf(0, 0, 0, 1, $mid),                                       // center
            6  => $xf(1, 0, 0, 1, $mid),                                       // int
            7  => $xf(164, 0, 0, 1, $mid),                                     // pct
            8  => $xf(165, 0, 0, 1, $mid),                                     // date
            9  => $xf(166, 0, 0, 1, $mid),                                     // time
            10 => $xf(0, 4, 3, 1, 'vertical="center"'),                        // total label
            11 => $xf(1, 4, 3, 1, 'horizontal="center" vertical="center"'),    // total int
            12 => $xf(164, 4, 3, 1, 'horizontal="center" vertical="center"'),  // total pct
            13 => $xf(0, 0, 4, 1, $top),
            14 => $xf(0, 0, 4, 1, $mid),
            15 => $xf(1, 0, 4, 1, $mid),
            16 => $xf(164, 0, 4, 1, $mid),
            17 => $xf(165, 0, 4, 1, $mid),
            18 => $xf(166, 0, 4, 1, $mid),
        ];

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="3"><numFmt numFmtId="164" formatCode="0.0%"/><numFmt numFmtId="165" formatCode="yyyy\-mm\-dd"/><numFmt numFmtId="166" formatCode="hh:mm"/></numFmts>'
            .'<fonts count="5">'
            .'<font><sz val="10"/><color rgb="FF1E293B"/><name val="Arial"/><family val="2"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Arial"/><family val="2"/></font>'
            .'<font><b/><sz val="15"/><color rgb="FF17352B"/><name val="Arial"/><family val="2"/></font>'
            .'<font><sz val="10"/><color rgb="FF64748B"/><name val="Arial"/><family val="2"/></font>'
            .'<font><b/><sz val="10"/><color rgb="FF17352B"/><name val="Arial"/><family val="2"/></font>'
            .'</fonts>'
            .'<fills count="5">'
            .'<fill><patternFill patternType="none"/></fill>'
            .'<fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF0F6E4C"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFD1FAE5"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'.$border.'</borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.count($xfs).'">'.implode('', $xfs).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    /* ====================================================================
     |  أدوات
     * ================================================================== */

    /** اسم العمود: 1 => A، 27 => AA */
    public static function col(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $s = chr(65 + $m).$s;
            $n = intdiv($n - 1, 26);
        }

        return $s;
    }

    /** يشطب المحارف غير المسموحة في XML ثم يهرّب الباقي */
    private static function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** رقم التاريخ في Excel (أيام منذ 1899-12-30) من المكونات المحلية للتاريخ */
    private static function dateSerial(DateTimeInterface $d): int
    {
        return (int) floor((gmmktime(0, 0, 0, (int) $d->format('n'), (int) $d->format('j'), (int) $d->format('Y')) - gmmktime(0, 0, 0, 12, 30, 1899)) / 86400);
    }

    /** الوقت كجزء من اليوم (0.5 = 12:00) */
    private static function timeFraction(DateTimeInterface $d): float
    {
        return round(((int) $d->format('G') * 3600 + (int) $d->format('i') * 60 + (int) $d->format('s')) / 86400, 10);
    }

    /** أرشيف zip بطريقة التخزين (بلا ضغط). @param array<string,string> $files اسم => محتوى */
    private static function zip(array $files): string
    {
        $now = time();
        $dosTime = (((int) date('H', $now)) << 11) | (((int) date('i', $now)) << 5) | ((int) date('s', $now) >> 1);
        $dosDate = (((int) date('Y', $now) - 1980) << 9) | (((int) date('n', $now)) << 5) | ((int) date('j', $now));

        $out = '';
        $central = '';
        $count = 0;

        foreach ($files as $name => $data) {
            $crc = crc32($data) & 0xFFFFFFFF;
            $size = strlen($data);
            $offset = strlen($out);

            // 0x0800 = أسماء الملفات بترميز UTF-8
            $out .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0).$name.$data;

            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0x0800, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset).$name;
            $count++;
        }

        $end = pack('VvvvvVVv', 0x06054B50, 0, 0, $count, $count, strlen($central), strlen($out), 0);

        return $out.$central.$end;
    }
}
