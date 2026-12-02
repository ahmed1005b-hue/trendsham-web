<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    // Keep existing fields (method/transaction_ref) for backward compatibility + add spec fields.
    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'paid_at' => 'datetime',
        'payer_reference_at' => 'datetime',
        'amount' => 'integer', // بالوحدة الصغرى (BIGINT)
    ];

    /** @var array<string, string> طرق الدفع كما تظهر للزبون والفريق والفاتورة */
    public const METHOD_LABELS = [
        'cash_on_delivery' => 'الدفع عند الاستلام',
        'card' => 'بطاقة بنكية',
        'sham_cash' => 'شام كاش',
        'wallet' => 'محفظة إلكترونية',
    ];

    /** طرق يدفع فيها الزبون قبل أن يصل الطلب للبائع: الطلب ينتظر تأكيد الدفع. */
    public const PREPAID_METHODS = ['card', 'sham_cash'];

    public static function methodLabel(?string $method): string
    {
        return __(self::METHOD_LABELS[$method] ?? (string) $method);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function customerCard()
    {
        return $this->belongsTo(CustomerCard::class);
    }
}
