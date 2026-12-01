<?php

return [
    // المدير لا يدخل لوحته قبل إعداد التحقق بخطوتين (رمز من تطبيق المصادقة على هاتفه)
    'admin_two_factor_required' => (bool) env('ADMIN_2FA_REQUIRED', true),

    // حساب المدير الأول الذي ينشئه db:seed. بلا كلمة سر في .env تُولَّد كلمة عشوائية وتُطبع مرة واحدة
    'seed_admin' => [
        'phone' => env('ADMIN_SEED_PHONE', '0999999999'),
        'email' => env('ADMIN_SEED_EMAIL', 'admin@trendsham.com'),
        'password' => env('ADMIN_SEED_PASSWORD'),
    ],
];
