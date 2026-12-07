<?php

namespace App\Console\Commands;

use App\Services\ImageSearch\ImageSearch;
use Illuminate\Console\Command;

/** البحث بالصورة: يحسب بصمات صور المنتجات الجديدة أو التي تغيّرت. مجدول كل 5 دقائق. */
class IndexProductImages extends Command
{
    protected $signature = 'products:index-images {--limit=200 : أكثر عدد صور في المرة} {--all : يكمل حتى تنتهي كل الصور}';

    protected $description = 'Compute the search-by-photo fingerprints of new or changed product images';

    public function handle(ImageSearch $search): int
    {
        if (! $search->enabled()) {
            $this->components->warn('Image search is not installed (IMAGE_SEARCH_MODEL).');

            return self::SUCCESS;
        }

        $total = 0;
        do {
            $done = $search->indexPending(max(1, (int) $this->option('limit')));
            $total += $done;
        } while ($done > 0 && $this->option('all'));

        $this->components->info("Indexed {$total} images.");

        return self::SUCCESS;
    }
}
