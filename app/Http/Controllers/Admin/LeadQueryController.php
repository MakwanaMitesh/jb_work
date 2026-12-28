<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadQuery;
use App\Services\LeadQueryService;
use App\Services\LeadWorkflow;
use App\Support\LeadTabs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The Query module: leads that have queries (only the ones the user may see), each lead's queries,
 * raising several at once, and changing a query's status. Rules in App\Services\LeadQueryService.
 */
class LeadQueryController extends Controller
{
    public function __construct(private LeadQueryService $queries, private LeadWorkflow $workflow) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($this->queries->navInfo($user)['show'], 403);

        $visible = $this->queries->visibleQueries($user);

        // Per lead: how many of its (visible) queries are in each status.
        $counts = (clone $visible)
            ->select('lead_queries.lead_id', 'lead_queries.status', DB::raw('COUNT(*) as total'), DB::raw('MAX(lead_queries.updated_at) as last_at'))
            ->groupBy('lead_queries.lead_id', 'lead_queries.status')
            ->get()
            ->groupBy('lead_id');

        $status = $request->input('status');
        $leadIds = $counts->filter(function ($rows) use ($status) {
            $byStatus = $rows->pluck('total', 'status');

            return match ($status) {
                'unresolved' => ($byStatus[LeadQuery::STATUS_OPEN] ?? 0) + ($byStatus[LeadQuery::STATUS_IN_PROGRESS] ?? 0) > 0,
                LeadQuery::STATUS_OPEN, LeadQuery::STATUS_IN_PROGRESS, LeadQuery::STATUS_RESOLVED => ($byStatus[$status] ?? 0) > 0,
                default => true,
            };
        })->keys();

        $leads = Lead::query()
            ->whereIn('id', $leadIds)
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->input('search');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('mobile_number', 'like', "%{$term}%"));
            })
            ->with(['currentRole'])
            ->get()
            ->map(function (Lead $lead) use ($counts) {
                $byStatus = $counts[$lead->id]->pluck('total', 'status');
                $queryCounts = [
                    'open' => (int) ($byStatus[LeadQuery::STATUS_OPEN] ?? 0),
                    'in_progress' => (int) ($byStatus[LeadQuery::STATUS_IN_PROGRESS] ?? 0),
                    'resolved' => (int) ($byStatus[LeadQuery::STATUS_RESOLVED] ?? 0),
                ];
                $queryCounts['total'] = array_sum($queryCounts);
                $lead->query_counts = $queryCounts;
                $lead->query_last_at = $counts[$lead->id]->max('last_at');

                return $lead;
            })
            // Leads with work still open first, then most recently updated.
            ->sortBy([
                fn ($a, $b) => ($b->query_counts['open'] + $b->query_counts['in_progress'] > 0) <=> ($a->query_counts['open'] + $a->query_counts['in_progress'] > 0),
                fn ($a, $b) => strcmp((string) $b->query_last_at, (string) $a->query_last_at),
            ])
            ->values();

        $totals = [
            'leads' => $leads->count(),
            'open' => $leads->sum(fn ($l) => $l->query_counts['open']),
            'in_progress' => $leads->sum(fn ($l) => $l->query_counts['in_progress']),
            'resolved' => $leads->sum(fn ($l) => $l->query_counts['resolved']),
        ];

        // The totals count every lead; the table shows one page.
        $perPage = in_array((int) $request->input('per_page'), [10, 25, 50, 100], true) ? (int) $request->input('per_page') : 25;
        $page = \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPage();
        $leads = (new \Illuminate\Pagination\LengthAwarePaginator(
            $leads->forPage($page, $perPage)->values(), $leads->count(), $perPage, $page,
            ['path' => \Illuminate\Pagination\LengthAwarePaginator::resolveCurrentPath()]
        ))->withQueryString();

        return view('admin.queries.index', compact('leads', 'totals'));
    }

    public function show(Request $request, Lead $lead): View
    {
        $user = $request->user();
        abort_unless($this->queries->canView($user, $lead), 403);

        $isSuper = $this->workflow->isSuperAdmin($user);
        $queries = ($isSuper || $this->queries->canRaise($user, $lead, null)
                ? $lead->queries()
                : $this->queries->visibleQueries($user)->where('lead_queries.lead_id', $lead->id)->orderBy('lead_queries.id'))
            ->with(['ownerRole', 'raiser', 'raisedRole', 'statusChanger'])
            ->get();

        $lead->load('roleAssignments.user');
        $raiseSources = $this->queries->raisableSources($user, $lead);
        $canRaise = $raiseSources !== [];
        $canOpenLead = $this->workflow->canAccessLead($user, $lead);

        return view('admin.queries.show', [
            'lead' => $lead,
            'queries' => $queries,
            'canRaise' => $canRaise,
            'raiseSources' => $raiseSources,
            'canOpenLead' => $canOpenLead,
            'service' => $this->queries,
            'moduleOptions' => LeadQueryService::moduleOptions(),
        ]);
    }

    public function store(Request $request, Lead $lead): RedirectResponse
    {
        $user = $request->user();
        $source = (string) $request->input('source', LeadQuery::SOURCE_VISIT_QUERY);
        abort_unless(isset(LeadQuery::SOURCES[$source]), 422, 'Unknown query tab.');
        abort_unless($this->queries->canRaise($user, $lead, $source), 403, 'You cannot raise queries on this lead.');

        $validated = $request->validate([
            'queries' => ['required', 'array', 'min:1', 'max:20'],
            'queries.*.module' => ['required', 'string', Rule::in(LeadQueryService::queryableModules($source))],
            'queries.*.description' => ['required', 'string', 'max:2000'],
            'queries.*.status' => ['required', 'string', Rule::in(array_keys(LeadQuery::STATUSES))],
        ], [
            'queries.*.module.required' => 'Select the module for every query.',
            'queries.*.description.required' => 'Write a description for every query.',
        ]);

        $count = $this->queries->raise($lead, $user, array_values($validated['queries']), $source);
        $message = $count . ' ' . ($count === 1 ? 'query' : 'queries') . ' created.';

        // From the lead's Visit Query / File Submit tab: back to that tab.
        if ($request->input('return_to') === 'lead') {
            return redirect()->to(route('admin.leads.edit', $lead) . '#' . LeadTabs::dom($source) . '-tab')->with('success', $message);
        }

        return redirect()->route('admin.queries.show', $lead)->with('success', $message);
    }

    public function updateStatus(Request $request, Lead $lead, LeadQuery $query): RedirectResponse
    {
        abort_unless($query->lead_id === $lead->id, 404);
        abort_unless($this->queries->canChangeStatus($request->user(), $query), 403, 'You cannot change this query.');

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(array_keys(LeadQuery::STATUSES))],
            'status_remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->queries->changeStatus($query, $request->user(), $validated['status'], $validated['status_remarks'] ?? null);

        return redirect()->route('admin.queries.show', $lead)
            ->with('success', "Query on {$query->moduleLabel()} marked {$query->statusLabel()}.");
    }
}
