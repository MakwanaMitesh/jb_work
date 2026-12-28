<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\HasPaginationPerPage;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Leads that were deleted (soft-deleted, with who and why). Nothing of theirs was removed — their
 * documents, generated files, queries and history are kept, just hidden — so they can be restored.
 */
class DeletedLeadController extends Controller
{
    use HasPaginationPerPage;

    public function index(): View
    {
        $this->authorize('leads.delete');

        $leads = Lead::onlyTrashed()
            ->with(['deletedBy', 'currentRole', 'loanProduct'])
            ->withCount(['queries', 'leadDocuments'])
            ->when(request('search'), fn ($q, $term) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('mobile_number', 'like', "%{$term}%")))
            ->latest('deleted_at')
            ->paginate($this->perPage(25))
            ->withQueryString();

        return view('admin.leads.deleted', compact('leads'));
    }

    public function restore(int $id): RedirectResponse
    {
        $this->authorize('leads.delete');

        $lead = Lead::onlyTrashed()->findOrFail($id);

        if ($other = \App\Support\LeadFieldRules::duplicateOf($lead->mobile_number, $lead)) {
            return back()->with('error', "Can't restore: " . \App\Support\LeadFieldRules::duplicateMessage($other));
        }

        $lead->restore();
        $lead->forceFill(['deleted_by' => null, 'delete_reason' => null])->saveQuietly();
        $lead->logActivity(auth()->id(), 'restored', 'Lead restored from Deleted Leads');

        return redirect()->route('admin.leads.show', $lead)->with('success', "Lead \"{$lead->name}\" restored.");
    }
}
