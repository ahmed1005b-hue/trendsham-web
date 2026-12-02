<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Services\Sms\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** رموز التحقق بواتساب بدل SMS: قالب المصادقة المعتمد، وبوابة SMS احتياطية حين يفشل واتساب. */
class WhatsAppOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.driver' => 'whatsapp',
            'sms.fallback' => null,
            'services.whatsapp' => ['token' => 'test-token', 'phone_id' => '1234', 'template' => 'otp_code', 'lang' => 'ar', 'version' => 'v21.0'],
        ]);
    }

    public function test_the_registration_code_is_sent_with_the_whatsapp_template(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);

        $this->postJson('/api/v1/auth/register', [
            'first_name' => 'A', 'last_name' => 'B', 'phone' => '0933555444', 'email' => 'wa@test.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ])->assertOk();

        $code = (string) Otp::latest('id')->value('code');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://graph.facebook.com/v21.0/1234/messages'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['to'] === '963933555444'
            && $request['template']['name'] === 'otp_code'
            && $request['template']['components'][0]['parameters'][0]['text'] === $code
            && $request['template']['components'][1]['parameters'][0]['text'] === $code);
    }

    public function test_a_failed_whatsapp_message_falls_back_to_sms_only_when_configured(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 131026, 'message' => 'not on WhatsApp']], 400)]);
        $sms = app(SmsService::class);

        $this->assertFalse($sms->sendCode('0933555444', '111222', 'الرمز: 111222'));

        config(['sms.fallback' => 'log']);
        $this->assertTrue($sms->sendCode('0933555444', '111222', 'الرمز: 111222'));
    }

    public function test_other_gateways_still_send_the_text_message(): void
    {
        Http::fake();
        config(['sms.driver' => 'log']);

        $this->assertTrue(app(SmsService::class)->sendCode('0933555444', '111222', 'الرمز: 111222'));
        Http::assertNothingSent();
    }
}
