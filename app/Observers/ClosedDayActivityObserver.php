<?php

namespace App\Observers;

use App\Enums\ActivityAction;
use App\Models\ClosedDay;
use App\Services\ActivityLogger;

/** إغلاق يوم وإعادة فتحه: سطر واحد لكل عملية مهما كان عدد المواعيد الملغاة */
class ClosedDayActivityObserver
{
    public function __construct(private ActivityLogger $logger) {}

    public function created(ClosedDay $day): void
    {
        $this->logger->log(ActivityAction::DayClosed, $day, ['note' => $day->reason]);
    }

    public function deleted(ClosedDay $day): void
    {
        $this->logger->log(ActivityAction::DayReopened, $day);
    }
}
