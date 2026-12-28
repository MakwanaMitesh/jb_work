<?php

namespace App\Support;

/**
 * Every tab of the Lead form, keyed by its permission module name (the `{module}` in the
 * `{module}.view` / `{module}.update` permissions — see PermissionSeeder::MODULES).
 *
 * This is the one place that maps those keys to everything else that names a tab differently:
 * the label shown on the form, PendencyService's module key (two differ), and the tab button id
 * in _form.blade.php. Order matches the order of the tabs on the form.
 *
 * A tab with a `group` is shown as a sub-tab under that group's top-level tab (GROUPS): DPR holds
 * DPR Report + Bank / Business / Loan Details, Sanction holds Sanction + Sanction PDC. Every sub-tab
 * is still its own permission module, assignable to a role on its own.
 *
 * Tabs in PLACEHOLDERS exist (name, permissions, role assignment) but have no fields yet.
 */
class LeadTabs
{
    /**
     * @var array<string, array{label: string, pendency: string, dom: string, group?: string, sub_label?: string}>
     */
    public const TABS = [
        'details_sheet' => ['label' => 'Details Sheet', 'pendency' => 'details_sheet', 'dom' => 'kyc'],
        'bank_loan' => ['label' => 'Pre Sanction', 'pendency' => 'bank_loan', 'dom' => 'bank-loan'],
        'application_form' => ['label' => 'Application Form', 'pendency' => 'application_form', 'dom' => 'application-form'],
        'or' => ['label' => 'Opinion Report', 'pendency' => 'opinion_report', 'dom' => 'opinion-report'],
        'sbi_stock_statement' => ['label' => 'Stock Statement', 'pendency' => 'stock_statement', 'dom' => 'stock-statement'],
        'documents' => ['label' => 'Documents', 'pendency' => 'documents', 'dom' => 'documents'],
        'cma' => ['label' => 'CMA', 'pendency' => 'cma', 'dom' => 'cma'],
        'dpr' => ['label' => 'DPR', 'pendency' => 'dpr', 'dom' => 'dpr', 'group' => 'dpr', 'sub_label' => 'DPR Report'],
        'bank_details' => ['label' => 'Bank Details', 'pendency' => 'bank_details', 'dom' => 'bank', 'group' => 'dpr'],
        'business_details' => ['label' => 'Business Details', 'pendency' => 'business_details', 'dom' => 'business', 'group' => 'dpr'],
        'loan_details' => ['label' => 'Loan Details', 'pendency' => 'loan_details', 'dom' => 'loan', 'group' => 'dpr'],
        'file_submit' => ['label' => 'File Submit', 'pendency' => 'file_submit', 'dom' => 'file-submit'],
        'bank_visit' => ['label' => 'Bank Visit', 'pendency' => 'bank_visit', 'dom' => 'bank-visit'],
        'visit_query' => ['label' => 'Visit Query', 'pendency' => 'visit_query', 'dom' => 'visit-query'],
        'sanction' => ['label' => 'Sanction', 'pendency' => 'sanction', 'dom' => 'sanction', 'group' => 'sanction', 'sub_label' => 'Sanction Details'],
        'sanction_pdc' => ['label' => 'Sanction PDC', 'pendency' => 'sanction_pdc', 'dom' => 'sanction-pdc', 'group' => 'sanction'],
        'disbursement' => ['label' => 'Disbursement', 'pendency' => 'disbursement', 'dom' => 'disbursement'],
        'post_inspection' => ['label' => 'Post Inspection', 'pendency' => 'post_inspection', 'dom' => 'post-inspection'],
        'subsidy_claim' => ['label' => 'Subsidy Claim', 'pendency' => 'subsidy_claim', 'dom' => 'subsidy-claim'],
    ];

    /**
     * Top-level tabs that hold sub-tabs: group key => label on the main tab bar.
     *
     * @var array<string, string>
     */
    public const GROUPS = [
        'dpr' => 'DPR',
        'sanction' => 'Sanction',
    ];

    /**
     * New tabs with only a name so far — their fields are still to be defined.
     *
     * @var array<int, string>
     */
    public const PLACEHOLDERS = [
        'file_submit', 'visit_query', 'sanction_pdc',
    ];

    /**
     * The main tab bar in order: each entry is either a plain tab key or a group key (type 'group').
     *
     * @return array<int, array{type: 'tab'|'group', key: string}>
     */
    public static function topLevel(): array
    {
        $items = [];
        $seenGroups = [];
        foreach (self::TABS as $key => $tab) {
            $group = $tab['group'] ?? null;
            if ($group === null) {
                $items[] = ['type' => 'tab', 'key' => $key];
            } elseif (! isset($seenGroups[$group])) {
                $seenGroups[$group] = true;
                $items[] = ['type' => 'group', 'key' => $group];
            }
        }

        return $items;
    }

    /**
     * @return array<int, string> tab keys inside $group, in form order
     */
    public static function childrenOf(string $group): array
    {
        return array_keys(array_filter(self::TABS, fn ($tab) => ($tab['group'] ?? null) === $group));
    }

    public static function groupOf(string $key): ?string
    {
        return self::TABS[$key]['group'] ?? null;
    }

    public static function groupLabel(string $group): string
    {
        return self::GROUPS[$group] ?? $group;
    }

    /** Label on a sub-tab button (the parent's own sub-tab gets a distinct name). */
    public static function subLabel(string $key): string
    {
        return self::TABS[$key]['sub_label'] ?? self::label($key);
    }

    public static function dom(string $key): string
    {
        return self::TABS[$key]['dom'] ?? $key;
    }

    public static function isPlaceholder(string $key): bool
    {
        return in_array($key, self::PLACEHOLDERS, true);
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_keys(self::TABS);
    }

    public static function label(string $key): string
    {
        return self::TABS[$key]['label'] ?? $key;
    }

    /**
     * @param array<int, string>|null $keys
     * @return array<int, string>
     */
    public static function labels(?array $keys): array
    {
        return array_map(fn ($k) => self::label($k), self::sorted($keys ?? []));
    }

    /**
     * Keeps only known tab keys, in form order.
     *
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    public static function sorted(array $keys): array
    {
        return array_values(array_intersect(self::keys(), $keys));
    }

    public static function pendencyKey(string $key): string
    {
        return self::TABS[$key]['pendency'] ?? $key;
    }

    public static function keyForPendency(string $pendencyKey): ?string
    {
        foreach (self::TABS as $key => $tab) {
            if ($tab['pendency'] === $pendencyKey) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Tab key for a PendencyService anchor like '#bank-tab' (null when it names no Lead tab).
     */
    public static function keyForAnchor(?string $anchor): ?string
    {
        if (! $anchor || ! preg_match('/^#(.+)-tab$/', $anchor, $m)) {
            return null;
        }
        foreach (self::TABS as $key => $tab) {
            if ($tab['dom'] === $m[1]) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Permissions a role needs to work a tab: every action the module defines when it may edit the
     * tab, only the read actions when it may only look — plus every subsection "view", since a
     * subsection the role can't see would leave holes in a tab it is meant to fill in.
     *
     * @return array<int, string>
     */
    public static function permissionsFor(string $key, bool $editable): array
    {
        $readActions = ['view', 'download'];
        $actions = array_keys(\Database\Seeders\PermissionSeeder::MODULES[$key] ?? []);
        if (! $editable) {
            $actions = array_values(array_intersect($actions, $readActions));
        } elseif ($key === 'documents') {
            // Document deletion is a destructive admin action, not part of filling the tab in.
            $actions = array_values(array_diff($actions, ['delete', 'download_all']));
        }

        $names = array_map(fn ($a) => "{$key}.{$a}", $actions);
        foreach (array_keys(\Database\Seeders\PermissionSeeder::LEAD_MODULE_SUBSECTIONS[$key] ?? []) as $sub) {
            $names[] = "{$key}.{$sub}.view";
        }

        if ($key === 'bank_loan') {
            // The Pre Sanction tab owns the SBI inspection sheet generated from it.
            $names = array_merge($names, $editable ? ['inspection_sheet.generate', 'inspection_sheet.download'] : ['inspection_sheet.download']);
        }

        return $names;
    }
}
