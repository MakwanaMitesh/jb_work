<?php

namespace App\Services;

use App\Models\BankVisitFile;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Uploads of the Bank Visit tab, sent with the lead form's Create / Update button:
 * bank_visit[pre_sanction_pdf] (one PDF, replaces the previous one) and
 * bank_visit[photos][] (images, added to the existing ones).
 */
class BankVisitFileService
{
    public const FIELD = 'bank_visit';

    public const MAX_PDF_KB = 20480;
    public const MAX_PHOTO_KB = 10240;
    public const MAX_PHOTOS_PER_SAVE = 30;
    public const PHOTO_MIMES = ['jpg', 'jpeg', 'png', 'webp'];

    public static function rules(): array
    {
        $f = self::FIELD;

        return [
            $f => ['nullable', 'array'],
            "{$f}.pre_sanction_pdf" => ['nullable', 'file', 'mimes:pdf', 'max:'.self::MAX_PDF_KB],
            "{$f}.photos" => ['nullable', 'array', 'max:'.self::MAX_PHOTOS_PER_SAVE],
            "{$f}.photos.*" => ['file', 'image', 'mimes:'.implode(',', self::PHOTO_MIMES), 'max:'.self::MAX_PHOTO_KB],
        ];
    }

    public static function messages(): array
    {
        $f = self::FIELD;

        return [
            "{$f}.pre_sanction_pdf.mimes" => 'The Pre Sanction file must be a PDF.',
            "{$f}.pre_sanction_pdf.max" => 'The Pre Sanction PDF may not be larger than '.(self::MAX_PDF_KB / 1024).' MB.',
            "{$f}.photos.max" => 'You can upload at most '.self::MAX_PHOTOS_PER_SAVE.' photos at a time.',
            "{$f}.photos.*.image" => 'Each bank visit photo must be an image (JPG, PNG or WEBP).',
            "{$f}.photos.*.mimes" => 'Each bank visit photo must be a JPG, PNG or WEBP image.',
            "{$f}.photos.*.max" => 'Each bank visit photo may not be larger than '.(self::MAX_PHOTO_KB / 1024).' MB.',
        ];
    }

    /**
     * Stores the submitted files. Returns silently when nothing was sent; aborts when files were
     * sent by someone who can't edit the Bank Visit tab of this lead.
     */
    public function saveFromRequest(Request $request, Lead $lead, User $user): void
    {
        $pdf = $request->file(self::FIELD.'.pre_sanction_pdf');
        $photos = array_filter((array) $request->file(self::FIELD.'.photos', []));

        if (! $pdf && ! $photos) {
            return;
        }

        if (! \App\Support\LeadModuleAccess::isModuleEditable($user, $lead, 'bank_visit')) {
            abort(403, 'You cannot upload Bank Visit files to this lead — the Bank Visit tab is not assigned to you.');
        }

        if ($pdf) {
            $lead->bankVisitFiles()->where('kind', BankVisitFile::KIND_PRE_SANCTION_PDF)->get()
                ->each(fn (BankVisitFile $old) => $this->delete($old));

            $this->store($lead, $user, $pdf, BankVisitFile::KIND_PRE_SANCTION_PDF);
            $lead->logActivity($user->id, 'document_uploaded', "Bank Visit: Pre Sanction PDF '{$pdf->getClientOriginalName()}' uploaded");
        }

        foreach ($photos as $photo) {
            $this->store($lead, $user, $photo, BankVisitFile::KIND_PHOTO);
        }
        if ($photos) {
            $count = count($photos);
            $lead->logActivity($user->id, 'document_uploaded', "Bank Visit: {$count} photo".($count === 1 ? '' : 's').' uploaded');
        }
    }

    public function delete(BankVisitFile $file): void
    {
        Storage::disk('public')->delete($file->file_path);
        $file->delete();
    }

    private function store(Lead $lead, User $user, \Illuminate\Http\UploadedFile $file, string $kind): BankVisitFile
    {
        return BankVisitFile::create([
            'lead_id' => $lead->id,
            'kind' => $kind,
            'file_path' => $file->store("leads/{$lead->id}/bank-visit", 'public'),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'file_size' => $file->getSize() ?: 0,
            'uploaded_by' => $user->id,
        ]);
    }
}
