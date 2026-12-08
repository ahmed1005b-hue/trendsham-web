<?php

namespace App\Services;

use App\Models\User;

/** رابط صفحة العنصر في لوحة المدير أو الموظف (لشغلي اليوم والبحث السريع). */
class StaffLinks
{
    /**
     * @param  array{type: string, id: int, slug?: string}  $item
     */
    public static function web(User $staff, array $item): string
    {
        $area = $staff->isAdmin() ? 'admin' : 'employee';

        return match ($item['type']) {
            'chat' => route($area.'.assistant-chats.show', $item['id']),
            'return' => route($area.'.returns.show', $item['id']),
            'order' => route($area.'.orders.show', $item['id']),
            'support' => route($area.'.support.show', $item['id']),
            'product' => $area === 'employee'
                ? route('employee.products.edit', $item['id'])
                : (isset($item['slug']) ? route('products.show', $item['slug']) : route('admin.products.index', ['filter' => 'pending'])),
            'store' => route('stores.show', $item['id']),
            default => route($area.'.dashboard'),
        };
    }
}
