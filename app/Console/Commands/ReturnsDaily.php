<?php

namespace App\Console\Commands;

use App\Returns\ReturnService;
use Illuminate\Console\Command;

/** المهمة اليومية للمرتجعات: تصعيد ما لم يرد عليه البائع، إغلاق المنتهية مهلتها، وتذكير المدير بما ينتظر الاسترداد. */
class ReturnsDaily extends Command
{
    protected $signature = 'returns:daily';

    protected $description = 'المرتجعات: تصعيد الطلبات المتأخرة وإغلاق ما انتهت مهلته';

    public function handle(ReturnService $service): int
    {
        $result = $service->runDaily();
        $reminded = $service->remindAwaitingRefund();

        $this->info("صُعِّد {$result['escalated']} طلب وأُغلق {$result['closed']} طلب، وذُكّر المدير بـ {$reminded} مرتجع ينتظر الاسترداد.");

        return self::SUCCESS;
    }
}
