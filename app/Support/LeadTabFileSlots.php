<?php

namespace App\Support;

/**
 * Upload slots of lead tabs whose content is files: tab key (LeadTabs) => slot key => definition.
 * `multiple` slots collect any number of files; single slots keep one (a new upload replaces it).
 * `mimes` (optional) narrows the allowed extensions — IMAGE_MIMES for photo-only slots, PDF_MIMES for PDF-only.
 * `required` (optional) slots must hold a file before the tab's role can submit the lead.
 * To give another tab uploads, add it here and include partials/tab-file-slots in its panel.
 */
class LeadTabFileSlots
{
    public const DEFAULT_MIMES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];
    public const IMAGE_MIMES = ['jpg', 'jpeg', 'png', 'webp'];
    public const PDF_MIMES = ['pdf'];
    public const DEFAULT_MAX_KB = 20480;
    public const MAX_FILES_PER_SAVE = 20;

    /**
     * @var array<string, array<string, array{label: string, multiple: bool, hint?: string, mimes?: array<int, string>, required?: bool}>>
     */
    public const SLOTS = [
        'sanction' => [
            'sanction_letter' => ['label' => 'Sanction Letter', 'multiple' => false, 'hint' => 'One PDF — a new upload replaces it', 'mimes' => self::PDF_MIMES, 'required' => true],
            'agreement' => ['label' => 'Agreement', 'multiple' => false, 'hint' => 'One PDF — a new upload replaces it', 'mimes' => self::PDF_MIMES, 'required' => true],
            'stamp_duty' => ['label' => 'Stamp Duty', 'multiple' => false, 'hint' => 'One PDF — a new upload replaces it', 'mimes' => self::PDF_MIMES, 'required' => true],
        ],
        'post_inspection' => [
            'invoice' => ['label' => 'Invoice', 'multiple' => true, 'hint' => 'One or more invoices'],
            'post_inspection_report' => ['label' => 'Post Inspection Report', 'multiple' => false],
            'completion_certificate' => ['label' => 'Completion Certificate', 'multiple' => false],
            'balance_sheet' => ['label' => 'Balance Sheet', 'multiple' => true, 'hint' => 'One or more years'],
        ],
        'subsidy_claim' => [
            'photo' => ['label' => 'Photo', 'multiple' => false, 'hint' => 'One photo — a new upload replaces it', 'mimes' => self::IMAGE_MIMES],
        ],
    ];

    public static function tabs(): array
    {
        return array_keys(self::SLOTS);
    }

    /** @return array<string, array{label: string, multiple: bool, hint?: string}> */
    public static function slotsFor(string $tab): array
    {
        return self::SLOTS[$tab] ?? [];
    }

    public static function get(string $tab, string $slot): ?array
    {
        return self::SLOTS[$tab][$slot] ?? null;
    }

    /** @return array<int, string> allowed extensions of a slot */
    public static function mimes(string $tab, string $slot): array
    {
        return self::SLOTS[$tab][$slot]['mimes'] ?? self::DEFAULT_MIMES;
    }

    public static function pdfOnly(string $tab, string $slot): bool
    {
        return self::mimes($tab, $slot) === self::PDF_MIMES;
    }

    public static function isRequired(string $tab, string $slot): bool
    {
        return (bool) (self::SLOTS[$tab][$slot]['required'] ?? false);
    }

    public static function imagesOnly(string $tab, string $slot): bool
    {
        return ! in_array('pdf', self::mimes($tab, $slot), true);
    }

    public static function label(string $tab, string $slot): string
    {
        return self::SLOTS[$tab][$slot]['label'] ?? $slot;
    }
}
