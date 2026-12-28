<?php

namespace App\Models;

use App\Support\LeadTabs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One query (issue) raised on a lead about one of its tabs (`module` = a LeadTabs key).
 * Raised by the role that checks the lead; fixed by the employee of the role that owns that tab
 * (`owner_role_id`), who also changes its status. See App\Services\LeadQueryService.
 */
class LeadQuery extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_RESOLVED = 'resolved';

    /** The lead tabs a query can be raised from (`source`). */
    public const SOURCE_VISIT_QUERY = 'visit_query';
    public const SOURCE_FILE_SUBMIT = 'file_submit';

    public const SOURCES = [
        self::SOURCE_VISIT_QUERY => 'Visit Query',
        self::SOURCE_FILE_SUBMIT => 'File Submit',
    ];

    public const STATUSES = [
        self::STATUS_OPEN => 'Open',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_RESOLVED => 'Resolved',
    ];

    /** Badge class per status. */
    public const STATUS_BADGES = [
        self::STATUS_OPEN => 'jb-badge-rose',
        self::STATUS_IN_PROGRESS => 'jb-badge-amber',
        self::STATUS_RESOLVED => 'jb-badge-emerald',
    ];

    protected $fillable = [
        'lead_id', 'source', 'module', 'description', 'status', 'owner_role_id', 'raised_by', 'raised_role_id',
        'status_remarks', 'status_changed_by', 'status_changed_at', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'status_changed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function ownerRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'owner_role_id');
    }

    public function raisedRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'raised_role_id');
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by')->withTrashed();
    }

    public function statusChanger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by')->withTrashed();
    }

    public function sourceLabel(): string
    {
        return self::SOURCES[$this->source] ?? self::SOURCES[self::SOURCE_VISIT_QUERY];
    }

    public function scopeFromSource(Builder $query, string $source): Builder
    {
        return $query->where('lead_queries.source', $source);
    }

    /** Not yet resolved: open or in progress. */
    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_RESOLVED);
    }

    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }

    public function moduleLabel(): string
    {
        $group = LeadTabs::groupOf($this->module);

        return ($group && $group !== $this->module ? LeadTabs::groupLabel($group) . ' › ' : '') . LeadTabs::label($this->module);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }

    public function statusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'jb-badge-slate';
    }
}
