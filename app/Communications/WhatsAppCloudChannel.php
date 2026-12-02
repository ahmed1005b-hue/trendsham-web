<?php

namespace App\Communications;

use App\Communications\Contracts\OtpChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * رمز التحقق عبر واتساب (WhatsApp Cloud API من Meta) بقالب من فئة «المصادقة» معتمد في حساب واتساب للأعمال:
 * نص القالب فيه الرمز {{1}}، وزر «نسخ الرمز» يأخذ الرمز نفسه.
 */
class WhatsAppCloudChannel implements OtpChannel
{
    /** @param  string  $phone  الرقم الدولي أرقاماً فقط بلا + (مثل 963933123456) */
    public function send(string $phone, string $code): bool
    {
        $cfg = config('services.whatsapp');

        if (empty($cfg['token']) || empty($cfg['phone_id'])) {
            Log::warning('WhatsApp Cloud: missing configuration (WHATSAPP_TOKEN / WHATSAPP_PHONE_ID)');

            return false;
        }

        try {
            $res = Http::withToken($cfg['token'])
                ->timeout(15)
                ->post("https://graph.facebook.com/{$cfg['version']}/{$cfg['phone_id']}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $phone,
                    'type' => 'template',
                    'template' => [
                        'name' => $cfg['template'],
                        'language' => ['code' => $cfg['lang']],
                        'components' => [
                            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                            ['type' => 'button', 'sub_type' => 'url', 'index' => '0',
                                'parameters' => [['type' => 'text', 'text' => $code]]],
                        ],
                    ],
                ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp Cloud exception', ['error' => $e->getMessage()]);

            return false;
        }

        if (! $res->successful()) {
            Log::warning('WhatsApp Cloud failed', [
                'status' => $res->status(),
                'code' => $res->json('error.code'),
                'error' => $res->json('error.message'),
            ]);

            return false;
        }

        return true;
    }
}
