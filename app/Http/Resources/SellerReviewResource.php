<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SellerReviewResource extends JsonResource
{
    /**
     * تقييم متجر عام: اسم المقيّم الأول فقط، لا هاتف ولا بريد ولا عنوان.
     * يبقى user.name لنسخ التطبيق القديمة.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $customerName = $this->relationLoaded('user') ? (filled($this->user?->first_name) ? $this->user->first_name : null) : null;

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'created_at' => $this->created_at,
            'customer_name' => $customerName,
            'user' => ['name' => $customerName],
            'product_name' => $this->orderItem?->product_name,
        ];
    }
}
