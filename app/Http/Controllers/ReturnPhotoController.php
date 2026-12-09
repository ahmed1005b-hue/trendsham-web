<?php

namespace App\Http\Controllers;

use App\Returns\Models\ReturnEvent;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * صورة أرفقها الزبون بطلب إرجاع أو اعتراض: محفوظة خارج المجلد العام، وتُفتح برابط موقّع مؤقت
 * لا يُعطى إلا في صفحات المرتجع (الزبون صاحبه، بائعه، فريق المنصة).
 */
class ReturnPhotoController extends Controller
{
    public function __invoke(ReturnEvent $event, int $index): BinaryFileResponse
    {
        $path = $event->photos[$index] ?? null;
        $disk = Storage::disk(ReturnEvent::PHOTO_DISK);
        abort_unless(is_string($path) && $disk->exists($path), 404);

        return response()->file($disk->path($path), ['Cache-Control' => 'private, max-age=3600']);
    }
}
