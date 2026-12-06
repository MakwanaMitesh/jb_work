<?php

namespace App\Models;

use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'guard_name',
        'description',
        'is_active',
        'sla_days',
        'lead_tabs',
        'lead_step',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'lead_tabs' => 'array',
            'lead_step' => 'integer',
            'sla_days' => 'integer',
        ];
    }

    /**
     * Roles that cannot be deactivated or deleted — the system depends on them.
     *
     * @var list<string>
     */
    public const PROTECTED_ROLES = ['Admin'];

    /**
     * Lead tabs (see App\Support\LeadTabs) this role fills in, in form order.
     *
     * @return array<int, string>
     */
    public function leadTabs(): array
    {
        return \App\Support\LeadTabs::sorted($this->lead_tabs ?? []);
    }

    public function isProtected(): bool
    {
        return in_array($this->name, self::PROTECTED_ROLES, true);
    }
}
