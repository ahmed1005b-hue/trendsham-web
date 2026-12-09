<?php

use App\Returns\Models\ReturnEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * صور المرتجعات القديمة تنتقل من المجلد العام إلى المجلد الخاص، فتُفتح برابط موقّع مؤقت فقط.
 * المسارات في القاعدة لا تتغير (نفس الاسم، قرص مختلف).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->move('public', ReturnEvent::PHOTO_DISK);
    }

    public function down(): void
    {
        $this->move(ReturnEvent::PHOTO_DISK, 'public');
    }

    private function move(string $from, string $to): void
    {
        $source = Storage::disk($from);
        $target = Storage::disk($to);

        DB::table('return_events')->whereNotNull('photos')->orderBy('id')
            ->each(function (object $event) use ($source, $target) {
                foreach (json_decode((string) $event->photos, true) ?: [] as $path) {
                    if (is_string($path) && $source->exists($path) && ! $target->exists($path)) {
                        $target->put($path, $source->get($path));
                        $source->delete($path);
                    }
                }
            });
    }
};
