<?php

namespace App\Events;

use App\Enums\ActivityAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * عملية إدارية لا تمر بحدث موديل واحد (توليد فترات بالجملة، تنظيف الوثائق، تصدير السجل…).
 * يلتقطها RecordStaffAction ويكتب سطرًا واحدًا في سجل النشاط.
 */
class StaffActionPerformed
{
    use Dispatchable;

    /** @param array<string, mixed> $meta */
    public function __construct(
        public ActivityAction $action,
        public ?Model $subject = null,
        public array $meta = [],
        public ?string $note = null,
    ) {}
}
