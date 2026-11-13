<?php

namespace App\Models;

use App\Enums\ActivityAction;
use App\Models\Builders\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * سطر في سجل النشاط. يُكتب مرة واحدة ولا يُعدَّل ولا يُحذف من التطبيق:
 * أحداث الموديل ترمي استثناءً، والـ Builder يمنع التعديل والحذف الجماعيين.
 * الكتابة تمر حصريًا عبر App\Services\ActivityLogger.
 */
class ActivityLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'actor_id', 'actor_role', 'action', 'subject_type', 'subject_id',
        'old_status', 'new_status', 'note', 'meta', 'ip_address', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'action'     => ActivityAction::class,
            'meta'       => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('سجل النشاط لا يُعدَّل.');
        });

        static::deleting(function () {
            throw new LogicException('سجل النشاط لا يُحذف.');
        });
    }

    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
