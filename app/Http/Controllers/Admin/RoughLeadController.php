<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoughLeadRequest;
use App\Http\Requests\Admin\UpdateRoughLeadRequest;
use App\Models\City;
use App\Models\Lead;
use App\Models\RoughLead;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RoughLeadController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('rough_leads.view');

        $query = RoughLead::with(['city', 'assignedEmployee', 'creator'])->visibleTo($request->user());

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $roughLeads = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')->paginate(15)->withQueryString();

        $canViewAll = RoughLead::canViewAll($request->user());

        return view('admin.rough_leads.index', compact('roughLeads', 'canViewAll'));
    }

    public function create(): View
    {
        $this->authorize('rough_leads.create');

        $cities = City::where('status', 'active')->orderBy('name')->get();
        $employees = $this->employeeOptions();

        return view('admin.rough_leads.create', compact('cities', 'employees'));
    }

    public function store(StoreRoughLeadRequest $request): RedirectResponse
    {
        $roughLead = RoughLead::create($request->validated() + ['created_by' => $request->user()->id]);

        return redirect()->route('admin.rough-leads.index')
            ->with('success', "Rough Lead \"{$roughLead->full_name}\" created successfully.");
    }

    public function show(RoughLead $roughLead): View
    {
        $this->authorize('rough_leads.view');
        $this->ensureVisible($roughLead);

        $roughLead->load(['city', 'assignedEmployee', 'convertedLead', 'creator']);

        return view('admin.rough_leads.show', compact('roughLead'));
    }

    public function edit(RoughLead $roughLead): View
    {
        $this->authorize('rough_leads.edit');
        $this->ensureVisible($roughLead);

        $cities = City::where('status', 'active')->orderBy('name')->get();
        $employees = $this->employeeOptions();

        return view('admin.rough_leads.edit', compact('roughLead', 'cities', 'employees'));
    }

    public function update(UpdateRoughLeadRequest $request, RoughLead $roughLead): RedirectResponse
    {
        $this->ensureVisible($roughLead);

        $roughLead->update($request->validated());

        return redirect()->route('admin.rough-leads.index')
            ->with('success', "Rough Lead \"{$roughLead->full_name}\" updated successfully.");
    }

    /**
     * Quick status change from the listing screen. "Converted" is not a
     * selectable value here — it is only ever reached through convert().
     */
    public function updateStatus(Request $request, RoughLead $roughLead): RedirectResponse
    {
        $this->authorize('rough_leads.change_status');
        $this->ensureVisible($roughLead);

        $selectable = array_keys(RoughLead::STATUSES);
        $selectable = array_diff($selectable, ['converted']);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in($selectable)],
        ]);

        if ($roughLead->isConverted()) {
            return redirect()->route('admin.rough-leads.index')
                ->with('error', 'This Rough Lead has already been converted and its status can no longer be changed.');
        }

        $roughLead->update(['status' => $validated['status']]);

        return redirect()->route('admin.rough-leads.index')
            ->with('success', 'Rough Lead status updated successfully.');
    }

    public function destroy(RoughLead $roughLead): RedirectResponse
    {
        $this->authorize('rough_leads.delete');
        $this->ensureVisible($roughLead);

        $roughLead->delete();

        return redirect()->route('admin.rough-leads.index')
            ->with('success', "Rough Lead \"{$roughLead->full_name}\" deleted.");
    }

    /**
     * Convert a Rough Lead into a Main Lead. The Rough Lead record is kept
     * (never duplicated into a new rough lead) and gains a reference to the
     * Lead it produced; a Rough Lead that already has that reference cannot
     * be converted again.
     */
    public function convert(\Illuminate\Http\Request $request, RoughLead $roughLead): RedirectResponse
    {
        $this->authorize('rough_leads.convert');
        $this->ensureVisible($roughLead);

        if ($roughLead->isConverted()) {
            return redirect()->route('admin.rough-leads.show', $roughLead)
                ->with('error', 'This Rough Lead has already been converted to a Main Lead.');
        }

        // One employee for every role that has lead tabs — they all start on the lead at once.
        $workflow = app(\App\Services\LeadWorkflow::class);
        $selection = (array) $request->input('role_assignments', []);
        if ($errors = $workflow->validateSelection($selection)) {
            return redirect()->route('admin.rough-leads.convert.form', $roughLead)->withInput()->withErrors($errors);
        }

        $lead = \Illuminate\Support\Facades\DB::transaction(function () use ($roughLead, $workflow, $selection, $request) {
            $lead = Lead::create([
                'name' => $roughLead->full_name,
                'email' => $roughLead->email,
                'mobile_number' => $roughLead->mobile_number,
                'alternate_mobile_number' => $roughLead->alternate_mobile_number,
                'city_id' => $roughLead->city_id,
                'assigned_employee_id' => $roughLead->assigned_employee_id,
                'source' => $roughLead->source,
                'status' => 'new',
                'notes' => trim(
                    'Converted from Rough Lead #' . $roughLead->id
                    . ($roughLead->loan_requirement ? ' — Requirement: ' . $roughLead->loan_requirement : '')
                    . ($roughLead->description ? "\n\n" . $roughLead->description : '')
                ),
            ]);

            $workflow->assignNewLead($lead, $selection, $request->user(), $request->input('remarks'));

            $roughLead->update([
                'converted_lead_id' => $lead->id,
                'converted_at' => now(),
                'status' => 'converted',
            ]);

            return $lead;
        });

        return redirect()->route('admin.rough-leads.show', $roughLead)
            ->with('success', "Rough Lead \"{$roughLead->full_name}\" converted to Main Lead successfully.");
    }

    /**
     * The conversion page: choose, for every role that has lead tabs, which employee works it.
     */
    public function convertForm(RoughLead $roughLead): View|RedirectResponse
    {
        $this->authorize('rough_leads.convert');
        $this->ensureVisible($roughLead);

        if ($roughLead->isConverted()) {
            return redirect()->route('admin.rough-leads.show', $roughLead)
                ->with('error', 'This Rough Lead has already been converted to a Main Lead.');
        }

        $assignmentPanel = app(\App\Services\LeadWorkflow::class)->assignmentPanel(null, auth()->user());

        return view('admin.rough_leads.convert', compact('roughLead', 'assignmentPanel'));
    }

    /** A rough lead someone else added is invisible (404) to an "own only" employee. */
    protected function ensureVisible(RoughLead $roughLead): void
    {
        abort_unless($roughLead->isVisibleTo(auth()->user()), 404);
    }

    protected function employeeOptions()
    {
        return User::where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('name', '!=', 'Agent'))
            ->orderBy('name')
            ->get();
    }
}
