<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\HasPaginationPerPage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreLeadRequest;
use App\Http\Requests\Admin\UpdateLeadRequest;
use App\Models\Lead;
use App\Models\Agent;
use App\Models\City;
use App\Exceptions\WorkflowException;
use App\Services\LeadWorkflow;
use App\Support\LeadModuleAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class LeadController extends Controller
{
    use HasPaginationPerPage;

    /**
     * Display a listing of the leads.
     */
    public function index(): View
    {
        $this->authorize('leads.view');

        $query = Lead::with(['agent', 'city', 'bank', 'loanProduct', 'constitution', 'assignedEmployee', 'currentRole', 'roleAssignments.user', 'roleAssignments.role']);

        $user = auth()->user();
        \App\Support\LeadModuleAccess::scopeVisibleTo($query, $user);

        if ($search = request('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('mobile_number', 'like', "%{$search}%");
            });
        }

        if ($status = request('status')) {
            $normalizedStatus = strtolower(str_replace(' ', '_', $status));
            $query->where('status', $normalizedStatus);
        }

        $cityParam = request('city_id') ?? request('city');
        if ($cityParam) {
            if ($cityParam === 'unassigned') {
                $query->whereNull('city_id');
            } elseif (is_numeric($cityParam)) {
                $query->where('city_id', (int)$cityParam);
            } else {
                $query->whereHas('city', function ($q) use ($cityParam) {
                    $q->where('name', 'like', $cityParam);
                });
            }
        }

        if ($employeeId = request('assigned_employee_id')) {
            $employeeId === 'unassigned'
                ? $query->whereNull('assigned_employee_id')
                : $query->where('assigned_employee_id', $employeeId);
        }

        foreach (['agent_id', 'loan_product_id', 'constitution_id'] as $filter) {
            if ($value = (int) request($filter)) {
                $query->where($filter, $value);
            }
        }

        // Role-assignment filters: leads where a given employee / role has been assigned.
        $workflow = app(LeadWorkflow::class);
        if ($roleId = (int) request('role_id')) {
            $query->whereHas('roleAssignments', fn ($q) => $q->where('role_id', $roleId));
        }
        if ($teamUserId = (int) request('team_user_id')) {
            $query->whereHas('roleAssignments', fn ($q) => $q->where('user_id', $teamUserId));
        }

        $sort = in_array(request('sort'), ['name', 'email', 'mobile_number', 'source', 'status', 'created_at', 'deadline']) ? request('sort') : 'created_at';
        $direction = request('direction') === 'asc' ? 'asc' : 'desc';

        // Paged by the server in every environment (it used to load every lead at once outside tests).
        $leads = $query->orderBy($sort, $direction)->orderBy('id', 'desc')->paginate($this->perPage(25))->withQueryString();

        $cities = City::orderBy('name')->get();
        $agents = Agent::orderBy('first_name')->get();
        $loanProducts = \App\Models\LoanProduct::orderBy('sort_order')->orderBy('name')->get();
        $constitutions = \App\Models\CustomerConstitution::orderBy('sort_order')->orderBy('name')->get();

        $tabRoles = $workflow->tabRoles();
        $assignableUsers = $workflow->isWorkflowUser($user)
            ? collect([$user])
            : \App\Models\User::whereHas('roles', fn ($q) => $q->where('name', '!=', 'Agent'))->orderBy('name')->get(['id', 'name']);

        return view('admin.leads.index', compact('leads', 'cities', 'agents', 'loanProducts', 'constitutions', 'sort', 'direction', 'workflow', 'tabRoles', 'assignableUsers'));
    }

    /**
     * Show the form for creating a new lead.
     */
    public function create(): View
    {
        $this->authorize('leads.create');

        $cities = City::where('status', 'active')->orderBy('name')->get();
        $agents = Agent::where('status', 'active')->orderBy('first_name')->get();
        $loanProducts = \App\Models\LoanProduct::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $constitutions = \App\Models\CustomerConstitution::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $assessmentYears = \App\Models\AssessmentYear::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $masterBanks = \App\Models\Bank::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $documentTypes = \App\Models\DocumentType::where('status', 'active')->ordered()->get();
        $assignmentPanel = app(LeadWorkflow::class)->assignmentPanel(null, auth()->user());

        return view('admin.leads.create', compact('cities', 'agents', 'loanProducts', 'constitutions', 'assessmentYears', 'masterBanks', 'documentTypes', 'assignmentPanel'));
    }

    /**
     * Store a newly created lead in storage.
     */
    public function store(StoreLeadRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $applicationForm = $validated['af'] ?? null;
        $stockStatement = $validated['ss'] ?? null;
        $opinionReport = $validated['opr'] ?? null;
        $cmaProfile = $validated['cma'] ?? null;
        $dprReport = $validated['dpr'] ?? null;
        $leadQueries = \App\Services\LeadQueryService::pullLeadFormRows($validated); // Admin's Visit Query / File Submit cards on Create
        unset($validated['af'], $validated['ss'], $validated['opr'], $validated['cma'], $validated['dpr'], $validated[\App\Services\LeadQueryService::LEAD_FORM_FIELD], $validated[\App\Services\LeadQueryService::LEAD_FORM_FIELDS[\App\Models\LeadQuery::SOURCE_FILE_SUBMIT]], $validated[\App\Services\BankVisitFileService::FIELD], $validated[\App\Services\LeadDisbursementService::FIELD], $validated[\App\Services\LeadDisbursementService::PRESENT_FIELD], $validated[\App\Services\LeadTabFileService::FIELD]);
        $validated['itr_details'] = $this->processItrDetailsFiles($request);
        $validated = \App\Support\LeadModuleAccess::filterFieldsForUser($request->user(), $validated);

        // One employee per role with lead tabs — checked before anything is saved.
        $workflow = app(LeadWorkflow::class);
        $selection = (array) $request->input('role_assignments', []);
        if ($errors = $workflow->validateSelection($selection)) {
            return redirect()->route('admin.leads.create')->withInput()->withErrors($errors);
        }

        // Lead, its tabs and its role assignments are one submission: all save or none.
        $lead = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $applicationForm, $stockStatement, $opinionReport, $cmaProfile, $dprReport, $request, $workflow, $selection, $leadQueries) {
            $lead = Lead::create($validated);
            $workflow->assignNewLead($lead, $selection, $request->user());
            $this->processLeadDocumentUploads($request, $lead);
            $this->saveApplicationForm($request, $lead, $applicationForm);
            $this->saveStockStatement($request, $lead, $stockStatement);
            $this->saveOpinionReport($request, $lead, $opinionReport);
            $this->saveCmaProfile($request, $lead, $cmaProfile);
            $this->saveDprReport($request, $lead, $dprReport);
            // Admin's Visit Query cards on Create: created together with the lead (canRaise() decides).
            app(\App\Services\LeadQueryService::class)->raiseFromLeadForm($lead, $request->user(), $leadQueries);
            app(\App\Services\BankVisitFileService::class)->saveFromRequest($request, $lead, $request->user());
            app(\App\Services\LeadDisbursementService::class)->saveFromRequest($request, $lead, $request->user());
            app(\App\Services\LeadTabFileService::class)->saveFromRequest($request, $lead, $request->user());

            return $lead;
        });

        // "Create & Transfer to Next Role" on the first role's last tab: the lead is created, then
        // submitted straight away (a refused submit leaves it created, with the reason shown).
        if ($request->input('workflow_action') === 'submit' && LeadModuleAccess::canAccessLead($request->user(), $lead)) {
            return $this->performSubmit($request, $lead->fresh(), route('admin.leads.edit', $lead));
        }

        if ($this->isStaySave($request) && LeadModuleAccess::canAccessLead($request->user(), $lead)) {
            return redirect()->to(route('admin.leads.edit', $lead) . $this->nextTabFragment($request))
                ->with('success', match (true) {
                    $request->filled('stay_on_tab') => "Lead \"{$lead->name}\" created and saved.",
                    $this->nextTabFragment($request) !== '' => "Lead \"{$lead->name}\" saved. Continue with the next tab.",
                    default => "Lead \"{$lead->name}\" saved as draft.",
                });
        }

        return redirect()->route('admin.leads.index')
            ->with('success', "Lead \"{$lead->name}\" created successfully.");
    }

    /**
     * Display the specified lead.
     */
    public function show(Lead $lead, \App\Services\PendencyService $pendencyService): View
    {
        $this->authorize('leads.view');

        $user = auth()->user();
        if (! \App\Support\LeadModuleAccess::canAccessLead($user, $lead)) {
            abort(403, 'You do not have permission to view this lead.');
        }

        $workflow = app(LeadWorkflow::class);

        $employees = \App\Models\User::where('status', 'active')
            ->whereHas('roles', fn ($q2) => $q2->where('name', '!=', 'Agent'))
            ->orderBy('name')
            ->get();

        $lead->load([
            'visits.employee',
            'visits.creator',
            'activities.user',
            'assignments.employee',
            'assignments.assigner',
            'bank',
            'loanProduct',
            'constitution',
            'leadDocuments.documentType',
            'transfers.fromUser',
            'transfers.toUser',
            'transfers.transferrer',
        ]);

        $documentTypes = \App\Models\DocumentType::where('status', 'active')->ordered()->get();
        // Detail-page sections and report buttons per tab — see LeadWorkflow::tabAllows().
        $tabAllows = fn (string $module, bool $edit = false) => $workflow->tabAllows($user, $lead, $module, $edit);
        $assignmentPanel = $workflow->assignmentPanel($lead, $user);

        return view('admin.leads.show', compact(
            'lead', 'employees', 'documentTypes', 'tabAllows', 'assignmentPanel'
        ));
    }

    /**
     * Show the form for editing the specified lead.
     */
    public function edit(Lead $lead): View
    {
        $this->authorize('leads.edit');

        if (! LeadModuleAccess::canAccessLead(auth()->user(), $lead)) {
            abort(403, 'You do not have permission to edit this lead.');
        }

        $workflow = app(LeadWorkflow::class);
        $assignmentPanel = $workflow->assignmentPanel($lead, auth()->user());
        $canWorkOnLead = $workflow->canWorkOnLead(auth()->user(), $lead);

        $cities = City::where('status', 'active')->orderBy('name')->get();
        $agents = Agent::where('status', 'active')->orderBy('first_name')->get();
        $loanProducts = \App\Models\LoanProduct::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $constitutions = \App\Models\CustomerConstitution::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $assessmentYears = \App\Models\AssessmentYear::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $masterBanks = \App\Models\Bank::where('status', 'active')->orderBy('sort_order')->orderBy('name')->get();
        $documentTypes = \App\Models\DocumentType::where('status', 'active')->ordered()->get();

        $lead->load('leadDocuments.documentType', 'bankVisitFiles', 'disbursements', 'tabFiles');

        return view('admin.leads.edit', compact('lead', 'cities', 'agents', 'loanProducts', 'constitutions', 'assessmentYears', 'masterBanks', 'documentTypes', 'assignmentPanel', 'canWorkOnLead'));
    }

    /**
     * Saves the Application Form tab that rides along with the lead form.
     * Users without the permission simply don't have the tab, so a
     * submission from them is ignored rather than rejected.
     */
    private function saveApplicationForm(\Illuminate\Http\Request $request, Lead $lead, ?array $submitted): void
    {
        if ($submitted === null || ! $this->tabEditable($request, $lead, 'application_form') || ! $request->user()->can(\App\Services\ApplicationFormSaver::permissionFor($lead))) {
            return;
        }

        app(\App\Services\ApplicationFormSaver::class)->save($lead, $submitted, $request->user());
    }

    /**
     * Same pattern for the Stock Statement tab (inputs of the SBI Stock Statement workbook).
     */
    private function saveStockStatement(\Illuminate\Http\Request $request, Lead $lead, ?array $submitted): void
    {
        if ($submitted === null || ! $this->tabEditable($request, $lead, 'sbi_stock_statement') || ! $request->user()->can(\App\Services\StockStatementSaver::permissionFor($lead))) {
            return;
        }

        app(\App\Services\StockStatementSaver::class)->save($lead, $submitted, $request->user());
    }

    /**
     * Same pattern for the Opinion Report tab (inputs of the OR affidavit).
     */
    private function saveOpinionReport(\Illuminate\Http\Request $request, Lead $lead, ?array $submitted): void
    {
        if ($submitted === null || ! $this->tabEditable($request, $lead, 'or') || ! $request->user()->can(\App\Services\OpinionReportSaver::permissionFor($lead))) {
            return;
        }

        app(\App\Services\OpinionReportSaver::class)->save($lead, $submitted, $request->user());
    }

    /**
     * Same pattern for the CMA tab (the customer/profile values of the CMA workbook).
     */
    private function saveCmaProfile(\Illuminate\Http\Request $request, Lead $lead, ?array $submitted): void
    {
        if ($submitted === null || ! $this->tabEditable($request, $lead, 'cma') || ! $request->user()->can(\App\Services\CmaProfileSaver::permissionFor($lead))) {
            return;
        }

        app(\App\Services\CmaProfileSaver::class)->save($lead, $submitted, $request->user());
    }

    /**
     * Same pattern for the DPR tab (the per-lead values of the Detailed Project Report).
     */
    private function saveDprReport(\Illuminate\Http\Request $request, Lead $lead, ?array $submitted): void
    {
        if ($submitted === null || ! $this->tabEditable($request, $lead, 'dpr') || ! $request->user()->can(\App\Services\DprReportSaver::permissionFor($lead))) {
            return;
        }

        app(\App\Services\DprReportSaver::class)->save($lead, $submitted, $request->user());
    }

    /**
     * Update the specified lead in storage.
     */
    public function update(UpdateLeadRequest $request, Lead $lead): RedirectResponse
    {
        // Only the employees assigned on this lead (or a Super Admin) may change it — and each of them
        // only their own role's tabs (filterFieldsForUser() and the Savers' tab checks below).
        if (! LeadModuleAccess::canWorkOnLead($request->user(), $lead)) {
            abort(403, 'You do not have permission to edit this lead.');
        }

        $validated = $request->validated();
        $applicationForm = $validated['af'] ?? null;
        $stockStatement = $validated['ss'] ?? null;
        $opinionReport = $validated['opr'] ?? null;
        $cmaProfile = $validated['cma'] ?? null;
        $dprReport = $validated['dpr'] ?? null;
        unset($validated['af'], $validated['ss'], $validated['opr'], $validated['cma'], $validated['dpr'], $validated[\App\Services\LeadQueryService::LEAD_FORM_FIELD], $validated[\App\Services\LeadQueryService::LEAD_FORM_FIELDS[\App\Models\LeadQuery::SOURCE_FILE_SUBMIT]], $validated[\App\Services\BankVisitFileService::FIELD], $validated[\App\Services\LeadDisbursementService::FIELD], $validated[\App\Services\LeadDisbursementService::PRESENT_FIELD], $validated[\App\Services\LeadTabFileService::FIELD]);
        $validated['itr_details'] = $this->processItrDetailsFiles($request, $lead->itr_details);
        $validated = \App\Support\LeadModuleAccess::filterFieldsForUser($request->user(), $validated, $lead);

        \Illuminate\Support\Facades\DB::transaction(function () use ($lead, $validated, $applicationForm, $stockStatement, $opinionReport, $cmaProfile, $dprReport, $request) {
            $lead->update($validated);
            $this->processLeadDocumentUploads($request, $lead);
            $this->saveApplicationForm($request, $lead, $applicationForm);
            $this->saveStockStatement($request, $lead, $stockStatement);
            $this->saveOpinionReport($request, $lead, $opinionReport);
            $this->saveCmaProfile($request, $lead, $cmaProfile);
            $this->saveDprReport($request, $lead, $dprReport);
            app(\App\Services\BankVisitFileService::class)->saveFromRequest($request, $lead, $request->user());
            app(\App\Services\LeadDisbursementService::class)->saveFromRequest($request, $lead, $request->user());
            app(\App\Services\LeadTabFileService::class)->saveFromRequest($request, $lead, $request->user());
        });

        // "Submit & Transfer to Next Role" submits the whole form, so everything typed is saved
        // first (above) and only then is the hand-over attempted — a refused submit keeps the work.
        if ($request->input('workflow_action') === 'submit') {
            return $this->performSubmit($request, $lead->fresh(), route('admin.leads.edit', $lead));
        }

        if ($this->isStaySave($request)) {
            return redirect()->to(route('admin.leads.edit', $lead) . $this->nextTabFragment($request))
                ->with('success', match (true) {
                    $request->filled('stay_on_tab') => 'Saved.',
                    $this->nextTabFragment($request) !== '' => 'Saved. Continue with the next tab.',
                    default => 'Draft saved. You can continue later — the lead stays with you.',
                });
        }

        return redirect()->route('admin.leads.index')
            ->with('success', "Lead \"{$lead->name}\" updated successfully.");
    }

    /**
     * "#<tab>-tab" for "Save & Next" (the step bar's next_tab), so the edit page reopens on it.
     */
    private function nextTabFragment(\Illuminate\Http\Request $request): string
    {
        foreach (['stay_on_tab', 'next_tab'] as $field) {
            $tab = (string) $request->input($field, '');
            if (preg_match('/^[a-z][a-z-]*-tab$/', $tab)) {
                return '#' . $tab;
            }
        }

        return '';
    }

    /**
     * "Save as Draft", "Save & Next", or a tab's own save button (e.g. Visit Query's "Save queries",
     * which posts stay_on_tab): save and come back to the edit page instead of the list.
     */
    private function isStaySave(\Illuminate\Http\Request $request): bool
    {
        return $request->input('workflow_action') === 'draft' || $request->filled('stay_on_tab');
    }

    /**
     * Whether the submitting user may write the $module tab of $lead (see LeadWorkflow::tabAccess()).
     */
    private function tabEditable(\Illuminate\Http\Request $request, Lead $lead, string $module): bool
    {
        return LeadModuleAccess::tabAllows($request->user(), $lead, $module, true);
    }

    /**
     * Aborts unless the current user can see $lead and its $module tab — or, with $edit, edit it.
     * Guards every route that reads or writes one tab's data outside the main form.
     */
    private function guardTab(Lead $lead, string $module, bool $edit = false): void
    {
        if (! LeadModuleAccess::tabAllows(auth()->user(), $lead, $module, $edit)) {
            abort(403, 'You do not have access to this section of the lead.');
        }
    }

    /**
     * Download a lead document securely.
     */
    public function downloadDocument(Lead $lead, \App\Models\LeadDocument $document)
    {
        $this->authorize('documents.download');
        $this->guardTab($lead, 'documents');

        if ($document->lead_id !== $lead->id) {
            abort(403, 'Unauthorized access to lead document.');
        }

        if (!\Illuminate\Support\Facades\Storage::disk('public')->exists($document->file_path)) {
            abort(404, 'File not found.');
        }

        // ?inline=1 opens the file in the browser (View); otherwise it downloads.
        if (request()->boolean('inline')) {
            return \Illuminate\Support\Facades\Storage::disk('public')->response($document->file_path, $document->original_name);
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->download(
            $document->file_path,
            $document->original_name
        );
    }

    /**
     * View (?inline=1) or download a Bank Visit file — needs the Bank Visit tab.
     */
    public function downloadBankVisitFile(Lead $lead, \App\Models\BankVisitFile $file)
    {
        $this->authorize('bank_visit.view');
        $this->guardTab($lead, 'bank_visit');

        if ($file->lead_id !== $lead->id) {
            abort(404);
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $disk->exists($file->file_path)) {
            abort(404, 'File not found.');
        }

        return request()->boolean('inline')
            ? $disk->response($file->file_path, $file->original_name)
            : $disk->download($file->file_path, $file->original_name);
    }

    /**
     * Remove a Bank Visit file — needs the Bank Visit tab with edit access.
     */
    public function deleteBankVisitFile(Lead $lead, \App\Models\BankVisitFile $file): RedirectResponse
    {
        $this->authorize('bank_visit.update');
        $this->guardTab($lead, 'bank_visit', true);

        if ($file->lead_id !== $lead->id) {
            abort(404);
        }

        $name = $file->original_name;
        app(\App\Services\BankVisitFileService::class)->delete($file);
        $lead->logActivity(auth()->id(), 'document_deleted', "Bank Visit file '{$name}' removed");

        return redirect()->to(route('admin.leads.edit', $lead).'#bank-visit-tab')
            ->with('success', 'Bank Visit file removed.');
    }

    /**
     * View (?inline=1) or download a disbursement's quotation — needs the Disbursement tab.
     */
    public function downloadDisbursementQuotation(Lead $lead, \App\Models\LeadDisbursement $disbursement)
    {
        $this->authorize('disbursement.view');
        $this->guardTab($lead, 'disbursement');

        if ($disbursement->lead_id !== $lead->id || ! $disbursement->hasQuotation()) {
            abort(404);
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $disk->exists($disbursement->quotation_path)) {
            abort(404, 'File not found.');
        }

        $name = $disbursement->quotation_original_name ?: basename($disbursement->quotation_path);

        return request()->boolean('inline')
            ? $disk->response($disbursement->quotation_path, $name)
            : $disk->download($disbursement->quotation_path, $name);
    }

    /**
     * View (?inline=1) or download a file from a tab's upload slots — needs that tab.
     */
    public function downloadTabFile(Lead $lead, \App\Models\LeadTabFile $file)
    {
        if ($file->lead_id !== $lead->id) {
            abort(404);
        }
        $this->authorize("{$file->tab}.view");
        $this->guardTab($lead, $file->tab);

        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $disk->exists($file->file_path)) {
            abort(404, 'File not found.');
        }

        return request()->boolean('inline')
            ? $disk->response($file->file_path, $file->original_name)
            : $disk->download($file->file_path, $file->original_name);
    }

    /**
     * Remove a file from a tab's upload slots — needs that tab with edit access.
     */
    public function deleteTabFile(Lead $lead, \App\Models\LeadTabFile $file): RedirectResponse
    {
        if ($file->lead_id !== $lead->id) {
            abort(404);
        }
        $this->authorize("{$file->tab}.update");
        $this->guardTab($lead, $file->tab, true);

        $label = \App\Support\LeadTabs::label($file->tab).': '.\App\Support\LeadTabFileSlots::label($file->tab, $file->slot);
        $name = $file->original_name;
        app(\App\Services\LeadTabFileService::class)->delete($file);
        $lead->logActivity(auth()->id(), 'document_deleted', "{$label} '{$name}' removed");

        return redirect()->to(route('admin.leads.edit', $lead).'#'.\App\Support\LeadTabs::dom($file->tab).'-tab')
            ->with('success', 'File removed.');
    }

    /**
     * Delete a lead document securely.
     */
    public function deleteDocument(Lead $lead, \App\Models\LeadDocument $document): RedirectResponse
    {
        $this->authorize('documents.delete');
        $this->guardTab($lead, 'documents', true);

        if ($document->lead_id !== $lead->id) {
            abort(403, 'Unauthorized access to lead document.');
        }

        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($document->file_path)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($document->file_path);
        }

        $document->delete();

        return redirect()->back()->with('success', 'Document removed successfully.');
    }

    /**
     * Helper to process file uploads inside itr_details array.
     */
    protected function processItrDetailsFiles(\Illuminate\Http\Request $request, ?array $existingDetails = null): array
    {
        $itrDetails = $request->input('itr_details', []);
        if (!is_array($itrDetails)) {
            return [];
        }

        $processed = [];
        foreach ($itrDetails as $index => $item) {
            $row = [
                'assessment_year' => $item['assessment_year'] ?? '',
                'itr_audited' => $item['itr_audited'] ?? '',
                'audit_report' => null,
                'itr_file' => null,
                'computation' => null,
                'itr_form' => null,
            ];

            foreach (['audit_report', 'itr_file', 'computation', 'itr_form'] as $field) {
                if ($request->hasFile("itr_details.{$index}.{$field}")) {
                    $file = $request->file("itr_details.{$index}.{$field}");
                    $row[$field] = $file->store('leads/itr', 'public');
                } elseif (isset($item["existing_{$field}"])) {
                    $row[$field] = $item["existing_{$field}"];
                } elseif (isset($existingDetails[$index][$field])) {
                    $row[$field] = $existingDetails[$index][$field];
                }
            }

            $processed[] = $row;
        }

        return $processed;
    }

    /**
     * Helper to process dynamic lead document uploads.
     */
    protected function processLeadDocumentUploads(\Illuminate\Http\Request $request, Lead $lead): void
    {
        if ($request->hasFile('documents')) {
            $this->authorize('documents.upload');
            if (! $this->tabEditable($request, $lead, 'documents')) {
                abort(403, 'You cannot upload documents to this lead — the Documents tab is not assigned to you.');
            }
        }

        $documentTypes = \App\Models\DocumentType::where('status', 'active')->get();

        foreach ($documentTypes as $docType) {
            $code = $docType->code;
            $id = $docType->id;

            if ($docType->has_front_back) {
                foreach (['front', 'back'] as $side) {
                    $file = $request->file("documents.{$code}.{$side}") ?? $request->file("documents.{$id}.{$side}");
                    if ($file) {
                        $existing = $lead->leadDocuments()
                            ->where('document_type_id', $docType->id)
                            ->where('side', $side)
                            ->first();

                        if ($existing) {
                            if (\Illuminate\Support\Facades\Storage::disk('public')->exists($existing->file_path)) {
                                \Illuminate\Support\Facades\Storage::disk('public')->delete($existing->file_path);
                            }
                            $existing->delete();
                        }

                        $path = $file->store("leads/{$lead->id}/documents", 'public');
                        \App\Models\LeadDocument::create([
                            'lead_id' => $lead->id,
                            'document_type_id' => $docType->id,
                            'side' => $side,
                            'file_path' => $path,
                            'original_name' => $file->getClientOriginalName(),
                            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                            'file_size' => $file->getSize(),
                            'uploaded_by' => auth()->id(),
                        ]);
                    }
                }
            } elseif ($docType->allow_multiple) {
                $files = $request->file("documents.{$code}.files") ?? $request->file("documents.{$id}.files") ?? $request->file("documents.{$code}");
                if ($files) {
                    if (!is_array($files)) {
                        $files = [$files];
                    }
                    foreach ($files as $file) {
                        if ($file) {
                            $path = $file->store("leads/{$lead->id}/documents", 'public');
                            \App\Models\LeadDocument::create([
                                'lead_id' => $lead->id,
                                'document_type_id' => $docType->id,
                                'side' => null,
                                'file_path' => $path,
                                'original_name' => $file->getClientOriginalName(),
                                'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                                'file_size' => $file->getSize(),
                                'uploaded_by' => auth()->id(),
                            ]);
                        }
                    }
                }
            } else {
                $file = $request->file("documents.{$code}.file") ?? $request->file("documents.{$id}.file") ?? $request->file("documents.{$code}") ?? $request->file("documents.{$id}");
                if ($file) {
                    $existing = $lead->leadDocuments()
                        ->where('document_type_id', $docType->id)
                        ->first();

                    if ($existing) {
                        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($existing->file_path)) {
                            \Illuminate\Support\Facades\Storage::disk('public')->delete($existing->file_path);
                        }
                        $existing->delete();
                    }

                    $path = $file->store("leads/{$lead->id}/documents", 'public');
                    \App\Models\LeadDocument::create([
                        'lead_id' => $lead->id,
                        'document_type_id' => $docType->id,
                        'side' => null,
                        'file_path' => $path,
                        'original_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
                        'file_size' => $file->getSize(),
                        'uploaded_by' => auth()->id(),
                    ]);
                }
            }
        }
    }

    /**
     * Remove the specified lead from storage.
     */
    public function destroy(Lead $lead): RedirectResponse
    {
        $this->authorize('leads.delete');

        // A reason is required. The lead is soft-deleted: its documents, files, queries and history
        // are kept (hidden everywhere) and an Admin can restore it from Deleted Leads.
        $reason = request()->validate(['delete_reason' => ['required', 'string', 'min:5', 'max:1000']])['delete_reason'];
        $lead->forceFill(['deleted_by' => auth()->id(), 'delete_reason' => $reason])->saveQuietly();
        $lead->logActivity(auth()->id(), 'deleted', "Lead deleted: {$reason}");
        $lead->delete();

        return redirect()->route('admin.leads.index')
            ->with('success', "Lead \"{$lead->name}\" deleted. Its files and queries are kept — it can be restored from Deleted Leads.");
    }

    /**
     * Assign lead to an employee (the lead's overall representative).
     */
    public function assign(\Illuminate\Http\Request $request, Lead $lead): RedirectResponse
    {
        $this->authorize('leads.assign');

        $validated = $request->validate([
            'employee_id' => ['required', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $lead->assignTo($validated['employee_id'], auth()->id() ?? \App\Models\User::first()?->id ?? 1, $validated['notes']);

        return redirect()->route('admin.leads.show', $lead)
            ->with('success', 'Lead assigned successfully.');
    }

    /**
     * The current role's employee hands the lead to the next role (from the detail page; the Edit
     * page submits through update() so its unsaved changes are saved first).
     */
    public function submitRole(\Illuminate\Http\Request $request, Lead $lead): RedirectResponse
    {
        if (! LeadModuleAccess::canAccessLead($request->user(), $lead)) {
            abort(403, 'You do not have permission to act on this lead.');
        }

        return $this->performSubmit($request, $lead, route('admin.leads.show', $lead));
    }

    private function performSubmit(\Illuminate\Http\Request $request, Lead $lead, string $backTo): RedirectResponse
    {
        $validated = $request->validate([
            'submit_remarks' => ['nullable', 'string', 'max:1000'],
            'submit_role_id' => ['nullable', 'integer'],
        ]);

        try {
            $record = app(LeadWorkflow::class)->submit(
                $lead,
                $request->user(),
                $validated['submit_remarks'] ?? null,
                isset($validated['submit_role_id']) ? (int) $validated['submit_role_id'] : null,
            );
        } catch (WorkflowException $e) {
            if ($e->getCode() === 403) {
                abort(403, $e->getMessage());
            }

            return redirect()->to($backTo)->with('error', $e->getMessage());
        }

        $message = match ($record->action) {
            \App\Models\LeadTransfer::ACTION_COMPLETED => "{$record->from_role_name} submitted — all roles are done for lead \"{$lead->name}\".",
            \App\Models\LeadTransfer::ACTION_RETURNED => "Lead \"{$lead->name}\" returned to {$record->toUser?->name} ({$record->to_role_name}).",
            default => "Lead \"{$lead->name}\" submitted and transferred to {$record->toUser?->name} ({$record->to_role_name}).",
        };

        // The sender usually can't open the lead any more, so land them on their list.
        $stillVisible = LeadModuleAccess::canAccessLead($request->user(), $lead->fresh());

        return redirect()->to($stillVisible ? route('admin.leads.show', $lead) : route('admin.leads.index'))
            ->with('success', $message);
    }

    /**
     * The current role's employee temporarily sends the lead back to an earlier role for 1–12 hours
     * (only roles with "allow send back"). It returns to them when that role submits.
     */
    public function sendBack(\Illuminate\Http\Request $request, Lead $lead): RedirectResponse
    {
        if (! LeadModuleAccess::canAccessLead($request->user(), $lead)) {
            abort(403, 'You do not have permission to act on this lead.');
        }

        $validated = $request->validate([
            'send_back_role_id' => ['required', 'integer'],
            'send_back_hours' => ['required', 'integer', 'min:' . LeadWorkflow::SEND_BACK_MIN_HOURS, 'max:' . LeadWorkflow::SEND_BACK_MAX_HOURS],
            'send_back_remarks' => ['required', 'string', 'max:1000'],
            'submit_role_id' => ['nullable', 'integer'],
        ], [
            'send_back_remarks.required' => 'Write what needs to be done, so the earlier role knows why the lead came back.',
        ]);

        try {
            $record = app(LeadWorkflow::class)->sendBack(
                $lead,
                $request->user(),
                (int) $validated['send_back_role_id'],
                (int) $validated['send_back_hours'],
                $validated['send_back_remarks'],
                isset($validated['submit_role_id']) ? (int) $validated['submit_role_id'] : null,
            );
        } catch (WorkflowException $e) {
            if ($e->getCode() === 403) {
                abort(403, $e->getMessage());
            }

            return redirect()->route('admin.leads.show', $lead)->with('error', $e->getMessage());
        }

        $hours = (int) $validated['send_back_hours'];
        $stillVisible = LeadModuleAccess::canAccessLead($request->user(), $lead->fresh());

        return redirect()->to($stillVisible ? route('admin.leads.show', $lead) : route('admin.leads.index'))
            ->with('success', "Lead \"{$lead->name}\" sent back to {$record->toUser?->name} ({$record->to_role_name}) for {$hours} " . ($hours === 1 ? 'hour' : 'hours') . ". It comes back to you when they submit.");
    }

    /**
     * Gives one role's tabs on this lead to another employee of that role (Super Admin or
     * leads.assign). The change is kept in the lead's assignment history.
     */
    public function assignRole(\Illuminate\Http\Request $request, Lead $lead, \App\Models\Role $role): RedirectResponse
    {
        $workflow = app(LeadWorkflow::class);
        if (! $workflow->isSuperAdmin($request->user()) && ! $request->user()->can('leads.assign')) {
            abort(403);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $record = $workflow->reassign($lead, $role, $request->user(), (int) $validated['user_id'], $validated['remarks'] ?? null);
        } catch (WorkflowException $e) {
            return redirect()->route('admin.leads.show', $lead)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.leads.show', $lead)
            ->with('success', "{$role->name} tabs assigned to {$record->toUser?->name}.");
    }

    /**
     * Manually update lead status.
     */
    public function updateStatus(\Illuminate\Http\Request $request, Lead $lead): RedirectResponse
    {
        $this->authorize('leads.change_status');

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:new,visit_pending,visit_completed,documentation_pending,documentation_in_progress,documentation_completed,under_process,approved,rejected,completed,cancelled'],
        ]);

        $lead->update(['status' => $validated['status']]);

        return redirect()->route('admin.leads.show', $lead)
            ->with('success', 'Lead status updated successfully.');
    }

    /**
     * Generate the Pre-Sanction Inspection Sheet (Annexure V-A) PDF.
     */
    public function generateInspectionSheet(Lead $lead)
    {
        $this->authorize('inspection_sheet.generate');
        $this->guardTab($lead, 'bank_loan', true);

        $lead->loadMissing(['bank', 'loanProduct', 'city', 'constitution']);

        if (! $lead->isInspectionSheetApplicable()) {
            abort(404, 'Inspection Sheet is only available for SBI Business Loans.');
        }

        $bld = $lead->bank_loan_details ?? [];
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.leads.pdf.inspection_sheet', compact('lead', 'bld'));
        $pdf->setPaper('a4', 'portrait');

        $relativePath = 'inspection_sheets/' . $lead->id . '/inspection_sheet_lead_' . $lead->id . '.pdf';
        $destPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);
        if (! is_dir(dirname($destPath))) {
            mkdir(dirname($destPath), 0755, true);
        }
        file_put_contents($destPath, $pdf->output());

        return redirect()->back()->with('success', 'Inspection Sheet generated successfully.');
    }

    /**
     * Download the Pre-Sanction Inspection Sheet (Annexure V-A) PDF.
     * Only available when Bank is SBI and Loan Product is Business Loan.
     */
    public function downloadInspectionSheetPdf(Lead $lead)
    {
        $this->authorize('inspection_sheet.download');
        $this->guardTab($lead, 'bank_loan');

        $lead->loadMissing(['bank', 'loanProduct', 'city', 'constitution']);

        if (! $lead->isInspectionSheetApplicable()) {
            abort(404, 'Inspection Sheet is only available for SBI Business Loans.');
        }

        $relativePath = 'inspection_sheets/' . $lead->id . '/inspection_sheet_lead_' . $lead->id . '.pdf';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);

        if (is_file($fullPath)) {
            return \Illuminate\Support\Facades\Storage::disk('public')->download(
                $relativePath,
                'inspection_sheet_lead_' . $lead->id . '.pdf'
            );
        }

        if (! auth()->user()?->can('inspection_sheet.generate')) {
            abort(403, 'You do not have permission to generate Inspection Sheet.');
        }

        $bld = $lead->bank_loan_details ?? [];
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.leads.pdf.inspection_sheet', compact('lead', 'bld'));
        $pdf->setPaper('a4', 'portrait');

        $fileName = 'inspection_sheet_lead_' . $lead->id . '.pdf';

        return $pdf->download($fileName);
    }

    /**
     * Generate the Lead's CMA workbook from the master template.
     */
    public function generateCma(Lead $lead, \App\Services\CmaGenerator $generator)
    {
        $this->authorize('cma.generate');
        $this->guardTab($lead, 'cma', true);

        $generator->generate($lead);

        return redirect()->back()->with('success', 'CMA report generated successfully.')->with('open_tab', 'cma');
    }

    /**
     * Download the Lead's CMA workbook.
     */
    public function downloadCma(Lead $lead, \App\Services\CmaGenerator $generator)
    {
        $this->authorize('cma.download');
        $this->guardTab($lead, 'cma');

        $relativePath = 'cma/' . $lead->id . '/CMA.xlsx';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);

        if (! is_file($fullPath)) {
            if (auth()->user()?->can('cma.generate')) {
                $relativePath = $generator->generate($lead);
            } else {
                abort(403, 'You do not have permission to generate CMA.');
            }
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->download(
            $relativePath,
            'CMA_' . $lead->id . '.xlsx'
        );
    }

    /**
     * Generate the Lead's DPR document from the master template.
     */
    public function generateDpr(Lead $lead, \App\Services\DprGenerator $generator)
    {
        $this->authorize('dpr.generate');
        $this->guardTab($lead, 'dpr', true);

        $lead->load('bank');
        $generator->generate($lead);

        return redirect()->back()->with('success', 'DPR document generated successfully.')->with('open_tab', 'dpr');
    }

    /**
     * Download the Lead's DPR document.
     */
    public function downloadDpr(Lead $lead, \App\Services\DprGenerator $generator)
    {
        $this->authorize('dpr.download');
        $this->guardTab($lead, 'dpr');

        $relativePath = 'dpr/' . $lead->id . '/DPR.docx';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);

        if (! is_file($fullPath)) {
            if (auth()->user()?->can('dpr.generate')) {
                $lead->load('bank');
                $relativePath = $generator->generate($lead);
            } else {
                abort(403, 'You do not have permission to generate DPR.');
            }
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->download(
            $relativePath,
            'DPR_' . $lead->id . '.docx'
        );
    }

    /**
     * Generate the Lead's OR (opinion report) document from the master template.
     */
    public function generateOr(Lead $lead, \App\Services\OrGenerator $generator)
    {
        $this->authorize('or.generate');
        $this->guardTab($lead, 'or', true);

        $lead->load('bank');
        $generator->generate($lead);

        return redirect()->back()->with('success', 'Opinion Report generated successfully.')->with('open_tab', 'opinion-report');
    }

    /**
     * Download the Lead's OR (opinion report) document.
     */
    public function downloadOr(Lead $lead, \App\Services\OrGenerator $generator)
    {
        $this->authorize('or.download');
        $this->guardTab($lead, 'or');

        $relativePath = 'or/' . $lead->id . '/OR.docx';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);

        if (! is_file($fullPath)) {
            if (auth()->user()?->can('or.generate')) {
                $lead->load('bank');
                $relativePath = $generator->generate($lead);
            } else {
                abort(403, 'You do not have permission to generate OR.');
            }
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->download(
            $relativePath,
            'OR_' . $lead->id . '.docx'
        );
    }

    /**
     * Generate the Lead's SBI Stock Statement from the master template.
     */
    public function generateSbiStockStatement(Lead $lead, \App\Services\SbiStockStatementGenerator $generator)
    {
        $this->authorize('sbi_stock_statement.generate');
        $this->guardTab($lead, 'sbi_stock_statement', true);

        $lead->load('city');
        $generator->generate($lead);

        return redirect()->back()->with('success', 'SBI Stock Statement generated successfully.')->with('open_tab', 'stock-statement');
    }

    /**
     * Download the Lead's SBI Stock Statement.
     */
    public function downloadSbiStockStatement(Lead $lead, \App\Services\SbiStockStatementGenerator $generator)
    {
        $this->authorize('sbi_stock_statement.download');
        $this->guardTab($lead, 'sbi_stock_statement');

        $relativePath = 'sbi-stock-statement/' . $lead->id . '/SBI_Stock_Statement.xlsx';
        $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($relativePath);

        if (! is_file($fullPath)) {
            $altRelative = 'sbi_stock_statement/' . $lead->id . '/SBI_Stock_statement.xlsx';
            if (is_file(\Illuminate\Support\Facades\Storage::disk('public')->path($altRelative))) {
                $relativePath = $altRelative;
                $fullPath = \Illuminate\Support\Facades\Storage::disk('public')->path($altRelative);
            } elseif (auth()->user()?->can('sbi_stock_statement.generate')) {
                $lead->load('city');
                $relativePath = $generator->generate($lead);
            } else {
                abort(403, 'You do not have permission to generate SBI Stock Statement.');
            }
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->download(
            $relativePath,
            'SBI_Stock_Statement_' . $lead->id . '.xlsx'
        );
    }

    /**
     * Download all applicable and generated documents for the lead in a single ZIP file.
     */
    public function downloadAllDocuments(Lead $lead, \App\Services\LeadDocumentZipService $zipService)
    {
        $user = auth()->user();
        if (! LeadModuleAccess::canAccessLead($user, $lead)) {
            abort(403, 'You do not have permission to view this lead.');
        }
        if (! $user->hasRole('Admin') && ! $user->canAny([
            'cma.download',
            'dpr.download',
            'or.download',
            'sbi_stock_statement.download',
            'inspection_sheet.download',
            'documents.download',
        ])) {
            abort(403, 'You do not have permission to download generated documents.');
        }

        try {
            $zipPath = $zipService->createZip($lead);
            $fileName = 'Lead_' . $lead->id . '_All_Documents.zip';

            return response()->download($zipPath, $fileName)->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Could not create document archive: ' . $e->getMessage());
        }
    }

    /**
     * Download all files uploaded for the given lead in a single ZIP file.
     */
    public function downloadAllUploadedDocuments(Lead $lead, \App\Services\LeadDocumentZipService $zipService)
    {
        $this->authorize('documents.download_all');
        $this->guardTab($lead, 'documents');

        try {
            $zipPath = $zipService->createUploadedDocumentsZip($lead);

            $sanitizedName = preg_replace('/[^a-zA-Z0-9_-]/', '_', trim($lead->business_name ?: $lead->firm_name ?: $lead->name));
            $sanitizedName = trim(preg_replace('/_+/', '_', $sanitizedName), '_');
            if (empty($sanitizedName)) {
                $sanitizedName = 'Lead_' . $lead->id;
            }
            $fileName = $sanitizedName . '_Uploaded_Documents.zip';

            return response()->download($zipPath, $fileName)->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'No documents available for download.');
        }
    }

    /**
     * Realtime preview of the "Inspection Remarks / Observations" paragraph
     * while creating/editing a Lead, generated from whatever the user has
     * typed so far (nothing here is persisted).
     */
    public function previewInspectionRemarks(\Illuminate\Http\Request $request)
    {
        if (! $request->user()->can('leads.create') && ! $request->user()->can('leads.edit')) {
            abort(403);
        }

        $data = $request->only([
            'name', 'business_name', 'firm_name', 'business_address',
            'business_activity', 'business_experience', 'no_of_manpower',
            'term_loan_machinery_details', 'term_loan_amount',
            'visit_office_date', 'office_tvr_result',
        ]);

        if ($constitutionId = $request->input('constitution_id')) {
            $data['constitution_name'] = \App\Models\CustomerConstitution::find($constitutionId)?->name;
        }

        if ($cityId = $request->input('city_id')) {
            $data['city_name'] = City::find($cityId)?->name;
        }

        return response()->json([
            'remarks' => \App\Support\InspectionSheetRemarks::generateFromInputs($data),
        ]);
    }
}
