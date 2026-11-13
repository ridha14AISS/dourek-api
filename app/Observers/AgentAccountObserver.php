<?php

namespace App\Observers;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\ActivityLogger;

/** إدارة حسابات الأعوان: إنشاء، إيقاف، إعادة تفعيل، كلمة مرور جديدة، حذف */
class AgentAccountObserver
{
    public function __construct(private ActivityLogger $logger) {}

    public function created(User $user): void
    {
        if ($this->isAgent($user)) {
            $this->logger->log(ActivityAction::AgentCreated, $user);
        }
    }

    public function updated(User $user): void
    {
        if (! $this->isAgent($user)) {
            return;
        }

        if ($user->wasChanged('is_active')) {
            $this->logger->log(
                $user->is_active ? ActivityAction::AgentReactivated : ActivityAction::AgentSuspended,
                $user
            );
        }

        if ($user->wasChanged('password')) {
            $this->logger->log(ActivityAction::AgentPasswordReset, $user);
        }
    }

    public function deleted(User $user): void
    {
        if ($this->isAgent($user)) {
            $this->logger->log(ActivityAction::AgentDeleted, $user);
        }
    }

    private function isAgent(User $user): bool
    {
        return $user->role === UserRole::Agent;
    }
}
