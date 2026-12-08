<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * يسجّل ما يكتبه الزبائن في البحث، مجمّعاً لكل كلمة في اليوم، حتى يعرف البائع شو مطلوب
 * وشو دوّروا عليه وما لقوه. لا يحفظ من بحث، ولا يُفشل البحث إن تعطّل التسجيل.
 */
final class SearchLog
{
    public const MIN_LENGTH = 2;

    public const MAX_LENGTH = 100;

    public static function normalize(string $query): ?string
    {
        $term = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $query)));
        if (mb_strlen($term) < self::MIN_LENGTH) {
            return null;
        }

        return mb_substr($term, 0, self::MAX_LENGTH);
    }

    public static function record(?string $query, int $results): void
    {
        $term = self::normalize((string) $query);
        if ($term === null) {
            return;
        }

        $empty = $results === 0 ? 1 : 0;

        try {
            DB::table('search_logs')->upsert(
                [['term' => $term, 'day' => now()->toDateString(), 'searches' => 1, 'empty_searches' => $empty]],
                ['term', 'day'],
                ['searches' => DB::raw('searches + 1'), 'empty_searches' => DB::raw('empty_searches + '.$empty)],
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
