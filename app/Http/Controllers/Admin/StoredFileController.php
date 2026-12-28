<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\User;
use App\Services\LeadWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves files of the "public" disk (storage/app/protected) — customer KYC, bank statements, ITRs,
 * generated CMA / DPR / OR / stock statements, employees' and agents' KYC — only to a logged-in
 * user who may see them. The disk is no longer reachable directly: there is no public/storage link,
 * and Storage::disk('public')->url() points here (config/filesystems.php).
 *
 *   lead files (…/{lead id}/…, leads/itr/…)  → whoever may open that lead (LeadWorkflow::canAccessLead)
 *   employees/<photo>                         → any logged-in user (avatars in chat / lists)
 *   employees/{kyc,bank,resumes,insurance}/…  → that employee, or employees.view
 *   agents/…                                  → agents.view
 *   anything else                             → Super Admin only
 */
class StoredFileController extends Controller
{
    /** Folders whose second segment is the lead id. */
    private const LEAD_FOLDERS = ['lead-documents', 'leads', 'cma', 'dpr', 'or', 'sbi-stock-statement', 'sbi_stock_statement', 'inspection_sheets'];

    private const EMPLOYEE_FILE_COLUMNS = ['profile_photo_path', 'insurance_policy_pdf_path', 'resume_path', 'aadhaar_photo_path', 'pan_photo_path', 'bank_cheque_photo_path'];

    public function __construct(private LeadWorkflow $workflow) {}

    public function show(Request $request, string $path): StreamedResponse
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        abort_if($path === '' || str_contains($path, '..') || str_contains($path, "\0"), 404);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($path), 404);
        abort_unless($this->allowed($request->user(), $path), 403, 'You do not have access to this file.');

        $response = $request->boolean('download') ? $disk->download($path) : $disk->response($path);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, max-age=0, no-store');

        return $response;
    }

    private function allowed(?User $user, string $path): bool
    {
        if (! $user) {
            return false;
        }
        if ($this->workflow->isSuperAdmin($user)) {
            return true;
        }

        $parts = explode('/', $path);

        // ITR uploads sit in leads/itr/<file> (no lead id): find the lead that holds this path.
        if ($parts[0] === 'leads' && ($parts[1] ?? null) === 'itr') {
            // Stored JSON escapes "/" as "\/", so match on the (random, unique) file name, then confirm.
            $name = basename($path);
            $leads = Lead::where('itr_details', 'like', '%' . addcslashes($name, '%_\\') . '%')->get();
            $lead = $leads->first(fn (Lead $l) => collect($l->itr_details ?? [])->contains(fn ($row) => is_array($row) && in_array($path, $row, true)));

            return $lead !== null && $this->workflow->canAccessLead($user, $lead);
        }

        if (in_array($parts[0], self::LEAD_FOLDERS, true) && ctype_digit($parts[1] ?? '')) {
            $lead = Lead::find((int) $parts[1]);

            return $lead !== null && $this->workflow->canAccessLead($user, $lead);
        }

        if ($parts[0] === 'employees') {
            if (count($parts) === 2) {
                return true; // profile photo
            }
            if ($user->can('employees.view')) {
                return true;
            }

            return collect(self::EMPLOYEE_FILE_COLUMNS)->contains(fn ($column) => $user->{$column} === $path);
        }

        if ($parts[0] === 'agents') {
            return $user->can('agents.view');
        }

        return false;
    }
}
