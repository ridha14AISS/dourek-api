<?php

namespace App\Support;

/**
 * التقسيم الإداري الجزائري (58 ولاية، 1541 بلدية) من resources/data.
 * الخادم هو مرجع الأسماء: العميل يرسل الرموز فقط، والأسماء تُشتق هنا.
 */
final class Algeria
{
    /** @var array<string, array{code:string, ar:string, fr:string}>|null */
    private static ?array $wilayas = null;

    /** @var array<int, array{id:int, w:string, ar:string, fr:string}>|null */
    private static ?array $communes = null;

    /** @return array<string, array{code:string, ar:string, fr:string}> مفهرسة برمز الولاية "01".."58" */
    public static function wilayas(): array
    {
        if (self::$wilayas === null) {
            $list = json_decode((string) file_get_contents(resource_path('data/dz_wilayas.json')), true) ?: [];
            self::$wilayas = array_column($list, null, 'code');
        }

        return self::$wilayas;
    }

    /** @return array<int, array{id:int, w:string, ar:string, fr:string}> مفهرسة بمعرّف البلدية */
    public static function communes(): array
    {
        if (self::$communes === null) {
            $list = json_decode((string) file_get_contents(resource_path('data/dz_communes.json')), true) ?: [];
            self::$communes = array_column($list, null, 'id');
        }

        return self::$communes;
    }

    /** @return array{code:string, ar:string, fr:string}|null */
    public static function wilaya(string $code): ?array
    {
        return self::wilayas()[str_pad($code, 2, '0', STR_PAD_LEFT)] ?? null;
    }

    /** @return array{id:int, w:string, ar:string, fr:string}|null */
    public static function commune(int $id): ?array
    {
        return self::communes()[$id] ?? null;
    }

    /** البلدية موجودة وتنتمي إلى الولاية المعطاة */
    public static function communeBelongsTo(int $communeId, string $wilayaCode): bool
    {
        $commune = self::commune($communeId);

        return $commune !== null && $commune['w'] === str_pad($wilayaCode, 2, '0', STR_PAD_LEFT);
    }

    /** نص العنوان المخزَّن على الملف: «البلدية، ولاية X» */
    public static function addressFor(int $communeId): ?string
    {
        $commune = self::commune($communeId);
        if (! $commune) {
            return null;
        }
        $wilaya = self::wilaya($commune['w']);

        return $commune['ar'] . '، ولاية ' . ($wilaya['ar'] ?? $commune['w']);
    }
}
