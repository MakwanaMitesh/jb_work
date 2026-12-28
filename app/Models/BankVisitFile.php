<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file uploaded on a lead's Bank Visit tab — the Pre Sanction PDF or a visit photo.
 */
class BankVisitFile extends Model
{
    public const KIND_PRE_SANCTION_PDF = 'pre_sanction_pdf';
    public const KIND_PHOTO = 'photo';

    protected $table = 'lead_bank_visit_files';

    protected $fillable = [
        'lead_id',
        'kind',
        'file_path',
        'original_name',
        'mime_type',
        'file_size',
        'uploaded_by',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }
}
