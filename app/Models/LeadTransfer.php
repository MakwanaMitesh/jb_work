<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only history row for a Lead: who was given a role's tabs on it, and each role-to-role
 * handover (with the deadline it was due by). Rows can be created but never updated or deleted
 * through the application — the history must stay a faithful record of who handled what, when.
 */
class LeadTransfer extends Model
{
    public const ACTION_ASSIGNED = 'assigned';
    public const ACTION_REASSIGNED = 'reassigned';
    public const ACTION_TRANSFERRED = 'transferred';
    public const ACTION_COMPLETED = 'completed';
    public const ACTION_SENT_BACK = 'sent_back';
    public const ACTION_RETURNED = 'returned';

    /** Labels include the actions of the earlier, stage-based workflow, so old history still reads. */
    public const ACTION_LABELS = [
        self::ACTION_ASSIGNED => 'Assigned',
        self::ACTION_REASSIGNED => 'Reassigned',
        'created' => 'Created',
        'transferred' => 'Transferred',
        'completed' => 'Completed',
        self::ACTION_SENT_BACK => 'Sent Back (temporary)',
        self::ACTION_RETURNED => 'Returned',
    ];

    protected $fillable = [
        'lead_id',
        'action',
        'role_id',
        'from_stage_name',
        'from_role_name',
        'from_user_id',
        'to_stage_name',
        'to_role_name',
        'to_user_id',
        'transferred_by',
        'remarks',
        'transferred_at',
        'due_at',
    ];

    protected function casts(): array
    {
        return [
            'transferred_at' => 'datetime',
            'due_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Lead transfer history is permanent and cannot be modified.');
        });

        static::deleting(function () {
            throw new LogicException('Lead transfer history is permanent and cannot be deleted.');
        });
    }

    public function actionLabel(): string
    {
        return self::ACTION_LABELS[$this->action] ?? ucfirst($this->action);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id')->withTrashed();
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id')->withTrashed();
    }

    public function transferrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'transferred_by')->withTrashed();
    }
}
