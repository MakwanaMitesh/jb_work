<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadDisbursement;
use App\Models\User;
use App\Support\LeadModuleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Disbursement tab rows, sent with the lead form's Create / Update button as
 * disbursements[<key>][id, utr_number, disbursed_at, amount, vendor_name, vendor_gst_number,
 * quotation (file), remove_quotation]. The form also sends disbursements_present=1, so a row
 * left out of a submission is one the user removed — without that marker nothing is deleted.
 * Completely blank rows are ignored.
 */
class LeadDisbursementService
{
    public const FIELD = 'disbursements';
    public const PRESENT_FIELD = 'disbursements_present';

    public const MAX_ROWS = 50;
    public const MAX_QUOTATION_KB = 10240;
    public const QUOTATION_MIMES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    /** GSTIN: 2-digit state code, PAN, entity number, 'Z', check character. */
    public const GSTIN_REGEX = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    private const CONTENT_FIELDS = ['utr_number', 'disbursed_at', 'amount', 'vendor_name', 'vendor_gst_number'];

    public static function rules(): array
    {
        $f = self::FIELD;
        $anyOther = 'required_with:'.implode(',', array_map(fn ($c) => "{$f}.*.{$c}", self::CONTENT_FIELDS)).",{$f}.*.quotation";

        return [
            self::PRESENT_FIELD => ['nullable', 'boolean'],
            $f => ['nullable', 'array', 'max:'.self::MAX_ROWS],
            "{$f}.*.id" => ['nullable', 'integer'],
            "{$f}.*.utr_number" => ['nullable', $anyOther, 'string', 'max:50', 'regex:/^[A-Za-z0-9\-\/]+$/'],
            "{$f}.*.disbursed_at" => ['nullable', $anyOther, 'date'],
            "{$f}.*.amount" => ['nullable', $anyOther, 'numeric', 'min:0.01', 'max:9999999999999.99'],
            "{$f}.*.vendor_name" => ['nullable', 'string', 'max:150'],
            "{$f}.*.vendor_gst_number" => ['nullable', 'string', 'size:15', function ($attribute, $value, $fail) {
                if ($value !== null && ! preg_match(self::GSTIN_REGEX, strtoupper(trim($value)))) {
                    $fail('The vendor GST number is not a valid 15-character GSTIN (e.g. 24ABCDE1234F1Z5).');
                }
            }],
            "{$f}.*.quotation" => ['nullable', 'file', 'mimes:'.implode(',', self::QUOTATION_MIMES), 'max:'.self::MAX_QUOTATION_KB],
            "{$f}.*.remove_quotation" => ['nullable', 'boolean'],
        ];
    }

    public static function messages(): array
    {
        $f = self::FIELD;

        return [
            "{$f}.*.utr_number.required_with" => 'Enter the transaction (UTR) number for this disbursement.',
            "{$f}.*.utr_number.regex" => 'The UTR number may only contain letters, numbers, "-" and "/".',
            "{$f}.*.disbursed_at.required_with" => 'Enter the date and time of this disbursement.',
            "{$f}.*.amount.required_with" => 'Enter the amount of this disbursement.',
            "{$f}.*.amount.min" => 'The disbursement amount must be more than zero.',
            "{$f}.*.vendor_gst_number.size" => 'The vendor GST number must be exactly 15 characters.',
            "{$f}.*.quotation.mimes" => 'The quotation must be a PDF or an image (JPG, PNG, WEBP).',
            "{$f}.*.quotation.max" => 'The quotation may not be larger than '.(self::MAX_QUOTATION_KB / 1024).' MB.',
        ];
    }

    public function saveFromRequest(Request $request, Lead $lead, User $user): void
    {
        if (! $request->boolean(self::PRESENT_FIELD) && ! $request->has(self::FIELD)) {
            return;
        }
        if (! LeadModuleAccess::isModuleEditable($user, $lead, 'disbursement')) {
            return; // Not this user's tab: ignored, like the other tabs' fields.
        }

        $rows = (array) $request->input(self::FIELD, []);
        $existing = $lead->disbursements()->get()->keyBy('id');
        $kept = [];
        $created = $updated = 0;

        foreach ($rows as $key => $row) {
            $file = $request->file(self::FIELD.".{$key}.quotation");
            $values = $this->clean($row);
            if (! $file && ! array_filter($values, fn ($v) => $v !== null)) {
                continue; // blank row
            }

            $model = isset($row['id']) ? $existing->get((int) $row['id']) : null;
            if ($model) {
                $kept[] = $model->id;
                $model->fill($values + ['updated_by' => $user->id]);
            } else {
                $model = new LeadDisbursement($values + ['lead_id' => $lead->id, 'created_by' => $user->id, 'updated_by' => $user->id]);
            }

            if ($file) {
                $this->deleteQuotationFile($model);
                $model->fill([
                    'quotation_path' => $file->store("leads/{$lead->id}/disbursements", 'public'),
                    'quotation_original_name' => $file->getClientOriginalName(),
                    'quotation_mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                    'quotation_file_size' => $file->getSize() ?: 0,
                ]);
            } elseif (! empty($row['remove_quotation'])) {
                $this->deleteQuotationFile($model);
                $model->fill(['quotation_path' => null, 'quotation_original_name' => null, 'quotation_mime_type' => null, 'quotation_file_size' => null]);
            }

            $isNew = ! $model->exists;
            if ($isNew || $model->isDirty()) {
                $model->save();
                $isNew ? $created++ : $updated++;
            }
            $kept[] = $model->id;
        }

        $removed = 0;
        if ($request->boolean(self::PRESENT_FIELD)) {
            foreach ($existing->except($kept) as $gone) {
                $this->deleteQuotationFile($gone);
                $gone->delete();
                $removed++;
            }
        }

        $parts = array_filter([
            $created ? "{$created} added" : null,
            $updated ? "{$updated} updated" : null,
            $removed ? "{$removed} removed" : null,
        ]);
        if ($parts) {
            $lead->logActivity($user->id, 'disbursement', 'Disbursements: '.implode(', ', $parts));
        }
    }

    /** @return array<string, mixed> */
    private function clean(array $row): array
    {
        $str = fn ($v) => ($v = trim((string) $v)) === '' ? null : $v;
        $gst = $str($row['vendor_gst_number'] ?? null);

        return [
            'utr_number' => ($u = $str($row['utr_number'] ?? null)) ? strtoupper($u) : null,
            'disbursed_at' => $str($row['disbursed_at'] ?? null),
            'amount' => $str($row['amount'] ?? null),
            'vendor_name' => $str($row['vendor_name'] ?? null),
            'vendor_gst_number' => $gst ? strtoupper($gst) : null,
        ];
    }

    private function deleteQuotationFile(LeadDisbursement $row): void
    {
        if ($row->quotation_path) {
            Storage::disk('public')->delete($row->quotation_path);
        }
    }
}
