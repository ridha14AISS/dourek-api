<?php

namespace App\Listeners;

use App\Events\StaffActionPerformed;
use App\Services\ActivityLogger;

class RecordStaffAction
{
    public function __construct(private ActivityLogger $logger) {}

    public function handle(StaffActionPerformed $event): void
    {
        $this->logger->log($event->action, $event->subject, [
            'note' => $event->note,
            'meta' => $event->meta,
        ]);
    }
}
