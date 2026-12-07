<?php

namespace App\Services\ImageSearch;

/** تخزين البصمة كنص (base64 لأرقام float32) ومقارنة بصمتين. */
class ImageVectors
{
    /** @param  list<float>  $vector */
    public static function encode(array $vector): string
    {
        return base64_encode(pack('g*', ...$vector));
    }

    /** @return list<float>|null */
    public static function decode(?string $stored): ?array
    {
        $bytes = $stored === null ? false : base64_decode($stored, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) % 4 !== 0) {
            return null;
        }

        return array_values(unpack('g*', $bytes));
    }

    /**
     * التشابه بين بصمتين طولهما 1: من -1 إلى 1، وكلما اقترب من 1 تشابهت الصورتان.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function similarity(array $a, array $b): float
    {
        $count = min(count($a), count($b));
        $sum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $sum += $a[$i] * $b[$i];
        }

        return $sum;
    }
}
