<?php

namespace App\Services;

use App\Models\AdminActionAudit;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

class AdminAuditService
{
    public function available(): bool
    {
        return Schema::hasColumns((new AdminActionAudit)->getTable(), [
            'actor_id', 'action', 'target_type', 'target_id', 'reason', 'before_values', 'after_values', 'occurred_at', 'outcome', 'correlation_id',
        ]);
    }

    public function profileUpdated(User $actor, User $target, string $reason, array $before, array $after): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit recording requires the account transaction.');
        }

        $fields = array_flip(['name', 'phone']);
        $this->append($actor->id, 'user.profile.updated', 'user', $target->id, $reason,
            array_intersect_key($before, $fields), array_intersect_key($after, $fields));
    }

    public function passwordRecoveryRequested(User $actor, User $target, string $reason): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit recording requires the account transaction.');
        }

        $this->append($actor->id, 'user.password_recovery.issued', 'user', $target->id, $reason, [], []);
    }

    public function accountStatusChanged(User $actor, User $target, string $reason, string $before, string $after): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit recording requires the account transaction.');
        }

        $action = $after === 'suspended' ? 'user.account.suspended' : 'user.account.reactivated';
        $this->append($actor->id, $action, 'user', $target->id, $reason,
            ['account_status' => $before], ['account_status' => $after]);
    }

    public function propertyModerated(User $actor, Property $property, ?int $ownerId, bool $hidden, string $reason): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Audit recording requires the property transaction.');
        }

        $this->append($actor->id, $hidden ? 'property.listing.hidden' : 'property.listing.restored', 'property', $property->id, $reason,
            ['hidden' => ! $hidden], ['hidden' => $hidden, 'owner_id' => $ownerId]);
    }

    public function reportGenerated(User $actor, string $type, string $format, string $period): void
    {
        $this->append($actor->id, 'report.generated', 'report', 0, 'Administrator report generation', [],
            ['type' => $type, 'format' => $format, 'period' => $period]);
    }

    private function append(int $actorId, string $action, string $type, int $targetId, string $reason, array $before, array $after): void
    {
        $audit = new AdminActionAudit;
        $stored = $audit->forceFill([
            'actor_id' => $actorId, 'action' => $action, 'target_type' => $type, 'target_id' => $targetId,
            'reason' => $reason, 'before_values' => $before, 'after_values' => $after,
            'occurred_at' => now(), 'outcome' => 'succeeded', 'correlation_id' => (string) Str::uuid(),
        ])->save();
        if (! $stored) {
            throw new LogicException('The audit record could not be persisted.');
        }
    }
}
