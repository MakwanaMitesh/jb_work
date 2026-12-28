<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment entered on a lead's Disbursement tab.
 */
class LeadDisbursement extends Model
{
    protected $fillable = [
        'lead_id',
        'utr_number',
        'disbursed_at',
        'amount',
        'vendor_name',
        'vendor_gst_number',
        'quotation_path',
        'quotation_original_name',
        'quotation_mime_type',
        'quotation_file_size',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'disbursed_at' => 'datetime',
        'amount' => 'decimal:2',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function hasQuotation(): bool
    {
        return ! empty($this->quotation_path);
    }
}
