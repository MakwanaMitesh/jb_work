<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class RoughLead extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUSES = [
        'new' => 'New',
        'contacted' => 'Contacted',
        'interested' => 'Interested',
        'follow_up' => 'Follow-up',
        'qualified' => 'Qualified',
        'not_interested' => 'Not Interested',
        'converted' => 'Converted',
        'closed' => 'Closed',
    ];

    protected $fillable = [
        'full_name',
        'mobile_number',
        'alternate_mobile_number',
        'email',
        'city_id',
        'loan_requirement',
        'description',
        'source',
        'assigned_employee_id',
        'created_by',
        'status',
        'converted_lead_id',
        'converted_at',
    ];

    protected $casts = [
        'converted_at' => 'datetime',
    ];

    public function city()
    {
        return $this->belongsTo(City::class);
    }

    public function assignedEmployee()
    {
        return $this->belongsTo(User::class, 'assigned_employee_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * Admin, or anyone holding rough_leads.view_all, sees every rough lead.
     * rough_leads.convert implies it too: converting is a supervisor job done
     * on rough leads that other employees added.
     */
    public static function canViewAll(?User $user): bool
    {
        return $user !== null && (
            $user->hasRole('Admin')
            || $user->can('rough_leads.view_all')
            || $user->can('rough_leads.convert')
        );
    }

    /** Everyone else sees only the rough leads they added themselves. */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, ?User $user): \Illuminate\Database\Eloquent\Builder
    {
        if (static::canViewAll($user)) {
            return $query;
        }

        return $query->where('created_by', $user?->id ?? 0);
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::canViewAll($user) || ($user !== null && $this->created_by === $user->id);
    }

    public function convertedLead()
    {
        return $this->belongsTo(Lead::class, 'converted_lead_id');
    }

    public function isConverted(): bool
    {
        return ! is_null($this->converted_lead_id);
    }
}
