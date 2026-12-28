{{-- One lead's queries: the list (with status change for whoever may change it), and — for the role
     that checks the lead (Visit Query tab) or a Super Admin — a form to add several queries at once. --}}
@php
    use App\Models\LeadQuery;
    use App\Support\LeadTabs;

    $assignments = $lead->roleAssignments->keyBy('role_id');
    $user = auth()->user();
    $unresolved = $queries->reject->isResolved()->count();
@endphp
<x-admin-bootstrap-layout title="Queries · {{ $lead->name }}">
    <div class="mb-4">
        <nav class="jb-breadcrumb">
            <a href="{{ route('admin.queries.index') }}">Query</a>
            <svg width="14" height="14" viewBox="0 0 20 20" fill="currentColor" style="opacity:.6"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" /></svg>
            <span class="current">{{ $lead->name }}</span>
        </nav>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div>
                <h1 class="jb-page-title mb-0">Queries — {{ $lead->name }}</h1>
                <p class="m-0 mt-1" style="font-size:var(--text-sm);color:var(--slate-500)">
                    #{{ $lead->id }} · {{ $lead->mobile_number }} ·
                    {{ $queries->count() }} {{ Str::plural('query', $queries->count()) }}, {{ $unresolved }} unresolved
                </p>
            </div>
            @if ($canOpenLead)
                <a href="{{ route('admin.leads.show', $lead) }}" class="btn btn-outline-secondary">Open lead</a>
            @endif
        </div>
    </div>

    {{-- Existing queries --}}
    <div class="jb-card mb-4" style="overflow:hidden">
        <div class="jb-card-header d-flex align-items-center justify-content-between">
            <h3 class="jb-section-title m-0">Queries</h3>
            <span class="d-flex gap-1">
                @foreach (LeadQuery::STATUSES as $value => $label)
                    @php $n = $queries->where('status', $value)->count(); @endphp
                    @if ($n)<span class="jb-badge jb-badge-sm {{ LeadQuery::STATUS_BADGES[$value] }}">{{ $n }} {{ $label }}</span>@endif
                @endforeach
            </span>
        </div>

        @forelse ($queries as $query)
            @php
                $owner = $query->owner_role_id ? $assignments->get($query->owner_role_id) : null;
                $canChange = $service->canChangeStatus($user, $query);
                $isFixer = $service->isFixer($user, $query);
            @endphp
            <div class="jb-query-item {{ $query->isResolved() ? 'is-resolved' : '' }}" id="query-{{ $query->id }}">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="jb-query-no">Q{{ $loop->iteration }}</span>
                        <span class="jb-badge jb-badge-indigo">{{ $query->moduleLabel() }}</span>
                        <span class="jb-badge {{ $query->statusBadge() }}">{{ $query->statusLabel() }}</span>
                        <span class="jb-badge jb-badge-slate" title="The tab this query was raised from">From: {{ $query->sourceLabel() }}</span>
                    </div>
                    <div class="jb-muted text-end" style="font-size:var(--text-xs)">
                        Raised by <strong>{{ $query->raiser?->name ?? '—' }}</strong>{{ $query->raisedRole ? ' (' . $query->raisedRole->name . ')' : '' }}
                        · {{ $query->created_at->format('d M Y, h:i A') }}
                    </div>
                </div>

                <p class="jb-query-desc">{{ $query->description }}</p>

                <div class="d-flex flex-wrap gap-4 jb-muted" style="font-size:var(--text-xs)">
                    <span>To fix: <strong class="text-body">{{ $query->ownerRole?->name ?? 'No role owns this tab' }}</strong>{{ $owner?->user ? ' — ' . $owner->user->name : '' }}</span>
                    @if ($query->status_changed_at)
                        <span>Last change: {{ $query->statusChanger?->name ?? '—' }} · {{ $query->status_changed_at->format('d M, h:i A') }}</span>
                    @endif
                </div>
                @if ($query->status_remarks)
                    <div class="jb-query-remarks"><span class="fw-semibold">Remarks:</span> {{ $query->status_remarks }}</div>
                @endif

                <div class="d-flex flex-wrap align-items-end gap-2 mt-3">
                    @if ($isFixer && ! $query->isResolved() && $canOpenLead)
                        <a href="{{ route('admin.leads.edit', $lead) }}#{{ LeadTabs::dom($query->module) }}-tab" class="btn btn-sm btn-primary">Fix in lead → {{ LeadTabs::label($query->module) }}</a>
                    @endif
                    @if ($canChange)
                        <form method="POST" action="{{ route('admin.queries.status', [$lead, $query]) }}" class="d-flex flex-wrap align-items-end gap-2 ms-auto">
                            @csrf
                            @method('PATCH')
                            <select name="status" class="form-select form-select-sm" style="width:auto" aria-label="Status">
                                @foreach (LeadQuery::STATUSES as $value => $label)
                                    <option value="{{ $value }}" @selected($query->status === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <input type="text" name="status_remarks" maxlength="1000" class="form-control form-control-sm" style="width:16rem" placeholder="Remarks (what was fixed)">
                            <button type="submit" class="btn btn-sm btn-outline-primary">Update status</button>
                        </form>
                    @endif
                </div>
            </div>
        @empty
            <div class="text-center py-5 jb-muted">No queries on this lead yet.</div>
        @endforelse
    </div>

    {{-- Add queries --}}
    @if ($canRaise)
        <form method="POST" action="{{ route('admin.queries.store', $lead) }}" class="jb-card" style="overflow:hidden" id="add-queries">
            @csrf
            <div class="jb-card-header">
                <h3 class="jb-section-title m-0">Add Queries</h3>
                <p class="jb-muted m-0 mt-1" style="font-size:var(--text-xs)">Add one row per issue. Each query goes to the role that owns that module.</p>
            </div>
            <div class="p-4">
                @php $firstSource = array_key_first($raiseSources); @endphp
                @if (count($raiseSources) > 1)
                    <div class="mb-3" style="max-width:20rem">
                        <label class="jb-qr-label" for="query-source">Raised from</label>
                        <select id="query-source" name="source" class="form-select">
                            @foreach ($raiseSources as $value => $label)
                                <option value="{{ $value }}" @selected(old('source', $firstSource) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <input type="hidden" name="source" value="{{ $firstSource }}">
                @endif
                @include('admin.queries.partials.query-rows', ['field' => 'queries', 'required' => true, 'source' => $firstSource])
            </div>
            <div class="jb-card-footer d-flex flex-wrap justify-content-between gap-2 px-4 py-3 border-top">
                <span></span>
                <button type="submit" class="btn btn-primary">Save queries</button>
            </div>
        </form>

    @endif
</x-admin-bootstrap-layout>
