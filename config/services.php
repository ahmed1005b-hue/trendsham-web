<?php

return [
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
    ],
    // استوديو صور المنتجات: إزالة الخلفية مجاناً على السيرفر (انظر .env.example).
    'photo_studio' => [
        'python' => env('PHOTO_STUDIO_PYTHON'),
        'model' => env('PHOTO_STUDIO_MODEL'),
        'timeout' => (int) env('PHOTO_STUDIO_TIMEOUT', 120),
    ],
    // البحث بالصورة: بصمات CLIP على السيرفر نفسه (انظر .env.example). فارغ = الميزة مخفية.
    'image_search' => [
        'python' => env('IMAGE_SEARCH_PYTHON', env('PHOTO_STUDIO_PYTHON')),
        'model' => env('IMAGE_SEARCH_MODEL'),
        'timeout' => (int) env('IMAGE_SEARCH_TIMEOUT', 300),
        // المساعد الدائم الذي يُبقي النموذج محمّلاً (127.0.0.1 فقط). 0 = بدونه
        'worker_port' => (int) env('IMAGE_SEARCH_PORT', 8765),
        // أقل تشابه (0 إلى 1) ليظهر المنتج في النتائج
        'min_similarity' => (float) env('IMAGE_SEARCH_MIN_SIMILARITY', 0.7),
    ],
    'twilio' => [
        'sid' => env('TWILIO_SID'),
        'token' => env('TWILIO_TOKEN'),
        'from' => env('TWILIO_FROM'),
    ],

    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_id' => env('WHATSAPP_PHONE_ID'),
        'template' => env('WHATSAPP_TEMPLATE', 'otp_code'),
        'lang' => env('WHATSAPP_LANG', 'ar'),
        'version' => env('WHATSAPP_API_VERSION', 'v21.0'),
    ],

    'firebase' => [
        // ملف مفتاح حساب الخدمة (سرّي، خارج git). غيابه = الإرسال للهاتف معطّل بهدوء.
        'credentials' => env('FIREBASE_CREDENTIALS', 'storage/app/private/firebase-credentials.json'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],

    // الدخول بـ Google وFacebook (للعملاء فقط). المفاتيح في .env وحدها، لا في الكود.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
        // معرّفات إضافية لتطبيق Android/iOS مفصولة بفواصل (رمز الهوية يصدر لأحدها)
        'extra_client_ids' => env('GOOGLE_EXTRA_CLIENT_IDS'),
    ],
    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI', '/auth/facebook/callback'),
    ],
];
