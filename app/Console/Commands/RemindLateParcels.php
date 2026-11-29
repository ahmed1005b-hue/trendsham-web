<?php

namespace App\Console\Commands;

use App\Models\AppNotification;
use App\Models\SellerProfile;
use App\Models\Shipment;
use App\Services\EmployeeWorkload;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * تنبيه يومي لكل متجر عنده طرود لم يشحنها بعد مضي EmployeeWorkload::LATE_AFTER_DAYS أيام
 * (نفس تعريف «متأخرة» عند فريق المنصة). إشعار واحد لكل متجر يذكر أرقام الطلبات.
 */
class RemindLateParcels extends Command
{
    public const TYPE = 'seller_late_parcels';

    /** عدد أرقام الطلبات المذكورة في نص الإشعار. */
    private const LISTED_ORDERS = 5;

    protected $signature = 'sellers:remind-late-parcels';

    protected $description = 'Remind each store once a day about parcels it has not shipped in time';

    public function handle(): int
    {
        $sent = 0;
        $this->lateParcels()
            ->with(['order:id,order_number', 'seller:id,user_id,status'])
            ->get()
            ->groupBy('seller_profile_id')
            ->each(function (Collection $parcels) use (&$sent) {
                $seller = $parcels->first()->seller;
                if (! $seller || $seller->status !== 'approved') {
                    return;
                }
                $this->notify($seller, $parcels);
                $sent++;
            });

        $this->info("تنبيهات أُرسلت: {$sent}");

        return self::SUCCESS;
    }

    /** طرود قيد المراجعة أو التجهيز في طلبات وصلت للبائع منذ المهلة ولم تُؤرشف. */
    private function lateParcels(): Builder
    {
        return Shipment::query()
            ->whereIn('status', ['pending', 'processing'])
            ->whereHas('order', fn (Builder $order) => $order->releasedToSellers()
                ->whereNull('archived_at')
                ->where('created_at', '<=', now()->subDays(EmployeeWorkload::LATE_AFTER_DAYS)))
            ->orderBy('order_id');
    }

    /** @param  Collection<int, Shipment>  $parcels */
    private function notify(SellerProfile $seller, Collection $parcels): void
    {
        $numbers = $parcels->map(fn (Shipment $parcel) => '#'.$parcel->order->order_number);
        $listed = $numbers->take(self::LISTED_ORDERS)->implode('، ');
        if ($numbers->count() > self::LISTED_ORDERS) {
            $listed .= ' '.__('و:n غيرها', ['n' => $numbers->count() - self::LISTED_ORDERS]);
        }

        $link = $parcels->count() === 1
            ? route('seller.orders.show', $parcels->first()->order_id)
            : route('seller.orders.index');

        AppNotification::send($seller->user_id, self::TYPE,
            __('طرود متأخرة: :n لم تُشحن بعد', ['n' => $parcels->count()]),
            __('مضى أكثر من :days أيام على هذه الطلبات ولم تُشحن: :orders. جهّزها واشحنها، أو ألغِ ما لا تستطيع تجهيزه حتى يعرف الزبون.', [
                'days' => EmployeeWorkload::LATE_AFTER_DAYS,
                'orders' => $listed,
            ]),
            $link);
    }
}
