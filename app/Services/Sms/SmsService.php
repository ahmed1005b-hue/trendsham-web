<?php

namespace App\Services\Sms;

use App\Communications\WhatsAppCloudChannel;
use App\Services\Sms\Drivers\ClickSendSmsDriver;
use App\Services\Sms\Drivers\LogSmsDriver;
use App\Services\Sms\Drivers\TwilioSmsDriver;
use App\Services\Sms\Drivers\VonageSmsDriver;
use App\Support\MessageTranslator;
use App\Support\Phone;
use InvalidArgumentException;

class SmsService
{
    /**
     * الرسائل تُكتب بالعربية وتُترجم هنا: للغة المستلم إن عُرفت، وإلا لغة الطلب الحالي
     * (رموز التحقق يطلبها المستخدم بنفسه من التطبيق أو الموقع بلغته).
     */
    public function send(string $phone, string $message, ?string $locale = null, ?string $driver = null): bool
    {
        return $this->driver($driver ?? (string) config('sms.driver'))
            ->send($phone, MessageTranslator::translate($message, $locale) ?? $message);
    }

    /**
     * رمز تحقق. مع SMS_DRIVER=whatsapp يصل بقالب المصادقة المعتمد في واتساب (لا يقبل واتساب نصاً حراً)،
     * وإن فشل (الرقم بلا واتساب مثلاً) يصل $message برسالة نصية عبر SMS_FALLBACK_DRIVER إن ضُبطت.
     */
    public function sendCode(string $phone, string $code, string $message, ?string $locale = null): bool
    {
        if (config('sms.driver') !== 'whatsapp') {
            return $this->send($phone, $message, $locale);
        }

        $digits = Phone::normalize($phone);
        if ($digits !== null && app(WhatsAppCloudChannel::class)->send($digits, $code)) {
            return true;
        }

        $fallback = (string) config('sms.fallback');

        return $fallback !== '' && $fallback !== 'whatsapp' && $this->send($phone, $message, $locale, $fallback);
    }

    private function driver(string $name): SmsDriver
    {
        return match ($name) {
            'log' => new LogSmsDriver,
            'twilio', 'twilio_whatsapp' => new TwilioSmsDriver(
                (string) (config('sms.drivers.twilio.sid') ?: config('sms.drivers.twilio.account_sid')),
                (string) config('sms.drivers.twilio.token'),
                (string) config('sms.drivers.twilio.from'),
                $name === 'twilio_whatsapp',
            ),
            'vonage' => new VonageSmsDriver(
                config('sms.drivers.vonage.key'),
                config('sms.drivers.vonage.secret'),
                config('sms.drivers.vonage.from'),
            ),
            'clicksend' => new ClickSendSmsDriver(
                (string) config('sms.drivers.clicksend.username'),
                (string) config('sms.drivers.clicksend.api_key'),
                (string) config('sms.drivers.clicksend.from'),
            ),
            'whatsapp' => throw new InvalidArgumentException('واتساب يرسل رموز التحقق فقط (sendCode)، لا رسائل نصية.'),
            default => throw new InvalidArgumentException('SMS driver غير مدعوم: '.$name),
        };
    }
}
