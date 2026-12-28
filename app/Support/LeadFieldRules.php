<?php

namespace App\Support;

use App\Models\Lead;
use App\Services\LeadWorkflow;
use Closure;

/**
 * Format checks for the lead's identity / bank / amount fields, shared by Store- and UpdateLeadRequest.
 *
 *  - Aadhaar 12 digits, PAN ABCDE1234F, GST 15 characters (GSTIN), IFSC ABCD0123456.
 *  - Loan amounts are plain numbers: "1,00,000", "₹ 5,00,000" are cleaned to 100000 / 500000 before
 *    validation; words such as "1 lakh" are refused.
 *
 * A value already stored on the lead and sent back unchanged is not re-checked: leads saved before
 * these rules keep working (and a role that can't edit a tab is never blocked by another tab's old
 * data) until someone edits that field.
 */
class LeadFieldRules
{
    public const AMOUNT_FIELDS = ['required_loan_amount', 'cc_amount', 'term_loan_amount'];
    public const LOAN_ROW_AMOUNT_FIELDS = ['loan_amount', 'emi', 'outstanding_amount'];
    private const MAX_AMOUNT = 999999999999; // under 1 lakh crore

    /** Cleaned input to merge before validation (only the keys that changed). */
    public static function normalize(array $input): array
    {
        $out = [];
        $upper = fn ($v) => is_string($v) ? strtoupper(preg_replace('/\s+/', '', $v)) : $v;

        if (isset($input['aadhar_card']) && is_string($input['aadhar_card'])) {
            $out['aadhar_card'] = preg_replace('/[\s-]+/', '', $input['aadhar_card']);
        }
        foreach (['pan_card', 'gst_number'] as $field) {
            if (isset($input[$field])) {
                $out[$field] = $upper($input[$field]);
            }
        }
        foreach (self::AMOUNT_FIELDS as $field) {
            if (isset($input[$field])) {
                $out[$field] = self::cleanAmount($input[$field]);
            }
        }
        if (isset($input['bank_details']) && is_array($input['bank_details'])) {
            $out['bank_details'] = array_map(function ($row) use ($upper) {
                if (is_array($row) && isset($row['ifsc_code'])) {
                    $row['ifsc_code'] = $upper($row['ifsc_code']);
                }

                return $row;
            }, $input['bank_details']);
        }
        if (isset($input['current_loans']) && is_array($input['current_loans'])) {
            $out['current_loans'] = array_map(function ($row) {
                if (is_array($row)) {
                    foreach (self::LOAN_ROW_AMOUNT_FIELDS as $f) {
                        if (isset($row[$f])) {
                            $row[$f] = self::cleanAmount($row[$f]);
                        }
                    }
                }

                return $row;
            }, $input['current_loans']);
        }

        return $out;
    }

    /** "₹ 1,00,000.50" → "100000.50"; anything else is returned as typed (and then refused). */
    public static function cleanAmount(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $clean = preg_replace('/[\s,₹]|^rs\.?/i', '', trim($value));

        return is_numeric($clean) ? $clean : trim($value);
    }

    /**
     * Whether a report tab's linked value still matches the lead's: equal text, or the same amount
     * written differently ("5,00,000" and "500000"). Used for the tabs' linked_overrides.
     */
    public static function sameValue(mixed $a, mixed $b): bool
    {
        $a = (string) $a;
        $b = (string) $b;
        if ($a === $b) {
            return true;
        }
        $na = self::cleanAmount($a);
        $nb = self::cleanAmount($b);

        return is_numeric($na) && is_numeric($nb) && (float) $na === (float) $nb;
    }

    /** "750000" → "7,50,000" for documents; text that isn't a plain number is returned as it is. */
    public static function indianAmount(mixed $value): string
    {
        $clean = self::cleanAmount((string) $value);
        if (! is_numeric($clean)) {
            return (string) $value;
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $clean, 2), 2, null);
        $whole = ltrim($whole, '0') ?: '0';
        if (strlen($whole) > 3) {
            $whole = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($whole, 0, -3)) . ',' . substr($whole, -3);
        }

        return $whole . ($fraction !== null && (int) $fraction > 0 ? '.' . $fraction : '');
    }

    /** Rules that override the plain string rules of the lead requests. */
    public static function rules(?Lead $lead): array
    {
        $rules = [
            'aadhar_card' => ['nullable', 'string', self::pattern($lead, '/^\d{12}$/', 'The Aadhaar number must be exactly 12 digits.')],
            'pan_card' => ['nullable', 'string', self::pattern($lead, '/^[A-Z]{5}\d{4}[A-Z]$/', 'The PAN must look like ABCDE1234F (5 letters, 4 digits, 1 letter).')],
            'gst_number' => ['nullable', 'string', self::pattern($lead, '/^\d{2}[A-Z]{5}\d{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/', 'The GST number must be a 15-character GSTIN, e.g. 24ABCDE1234F1Z5.')],
            'bank_details.*.ifsc_code' => ['nullable', 'string', self::pattern($lead, '/^[A-Z]{4}0[A-Z0-9]{6}$/', 'The IFSC code must look like SBIN0001234 (4 letters, 0, then 6 letters/digits).')],
        ];
        foreach (self::AMOUNT_FIELDS as $field) {
            $rules[$field] = ['nullable', self::amount($lead)];
        }
        foreach (self::LOAN_ROW_AMOUNT_FIELDS as $field) {
            $rules["current_loans.*.{$field}"] = ['nullable', self::amount($lead)];
        }

        return $rules;
    }

    /**
     * Another lead still in progress with the same mobile number (last 10 digits), or null. Leads
     * whose workflow finished, or that were closed (rejected / cancelled / lost / completed), don't
     * count: the same customer may come back for a new loan.
     */
    public static function duplicateOf(?string $mobile, ?Lead $except = null): ?Lead
    {
        $digits = substr(preg_replace('/\D/', '', (string) $mobile), -10);
        if (strlen($digits) < 10) {
            return null;
        }

        return Lead::query()
            ->where('mobile_number', 'like', '%' . $digits)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
            ->whereNull('workflow_completed_at')
            ->whereNotIn('status', [...LeadWorkflow::CLOSED_STATUSES, Lead::STATUS_COMPLETED])
            ->orderBy('id')
            ->first();
    }

    public static function duplicateMessage(Lead $other): string
    {
        return "A lead with this mobile number is already in progress: {$other->name} (Lead #{$other->id}). Open that lead instead, or close it first.";
    }

    private static function pattern(?Lead $lead, string $regex, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($lead, $regex, $message) {
            if ($value === null || $value === '' || self::unchanged($lead, $attribute, $value)) {
                return;
            }
            if (! is_string($value) || ! preg_match($regex, $value)) {
                $fail($message);
            }
        };
    }

    private static function amount(?Lead $lead): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($lead) {
            if ($value === null || $value === '' || self::unchanged($lead, $attribute, $value)) {
                return;
            }
            if (! is_numeric($value) || (float) $value < 0 || (float) $value > self::MAX_AMOUNT) {
                $fail('Enter the amount as a number in rupees, e.g. 500000 (not "5 lakh").');
            }
        };
    }

    private static function unchanged(?Lead $lead, string $attribute, mixed $value): bool
    {
        if (! $lead) {
            return false;
        }
        $stored = data_get($lead, $attribute);
        if ($stored === null || $stored === '') {
            return false;
        }

        return strtoupper(preg_replace('/[\s-]+/', '', (string) $stored)) === strtoupper(preg_replace('/[\s-]+/', '', (string) $value));
    }
}
