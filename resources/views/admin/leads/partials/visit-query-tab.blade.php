{{--
    A query tab on the lead form — Visit Query or File Submit ($source, a LeadQuery::SOURCES key,
    default Visit Query): the queries raised from this tab, and — for whoever may raise them (Role 3 /
    Super Admin) — query cards (module, description, status), several at once.
    Edit: the cards belong to the separate #<tab>-form (edit.blade.php) and "Create Query" creates
    only the queries (the lead is not saved). Create: there's no lead yet, so a Super Admin's cards
    ride along with the lead form and are created with the lead (LeadQueryService::raiseFromLeadForm()).
    Every query, from either tab, is also listed in the Query module (sidebar).
--}}
@php
    use App\Models\LeadQuery;
    $source = $source ?? LeadQuery::SOURCE_VISIT_QUERY;
    $sourceDom = \App\Support\LeadTabs::dom($source);
    $queryService = app(\App\Services\LeadQueryService::class);
    $queries = $lead ? $lead->queries()->fromSource($source)->with('ownerRole')->get() : collect();
    $canRaiseHere = $lead
        ? $queryService->canRaise(auth()->user(), $lead, $source)
        : app(\App\Services\LeadWorkflow::class)->isSuperAdmin(auth()->user());
@endphp
<div id="{{ $sourceDom }}-panel" class="tab-panel jb-hidden">
    <div class="d-flex flex-column gap-4">
        <div class="border-bottom pb-3 d-flex flex-wrap align-items-start justify-content-between gap-2">
            <div>
                <h3 class="jb-section-title m-0">{{ LeadQuery::SOURCES[$source] }}</h3>
            </div>
            @if ($lead && $queries->isNotEmpty())
                <a href="{{ route('admin.queries.show', $lead) }}" class="btn btn-sm btn-outline-primary">Manage queries / change status</a>
            @endif
        </div>

        @if ($queries->isNotEmpty())
            <div>
                <div class="fw-semibold mb-2" style="font-size:var(--text-sm)">Existing queries ({{ $queries->count() }})</div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0" style="font-size:var(--text-sm)">
                        <thead>
                            <tr><th>#</th><th>Module</th><th>Description</th><th>To fix</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($queries as $query)
                                <tr>
                                    <td class="jb-muted">Q{{ $loop->iteration }}</td>
                                    <td><span class="jb-badge jb-badge-indigo">{{ $query->moduleLabel() }}</span></td>
                                    <td style="max-width:28rem;white-space:pre-wrap">{{ Str::limit($query->description, 200) }}</td>
                                    <td>{{ $query->ownerRole?->name ?? '—' }}</td>
                                    <td><span class="jb-badge {{ $query->statusBadge() }}">{{ $query->statusLabel() }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if ($canRaiseHere)
            <div>
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="jb-qr-section-icon">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01"/></svg>
                    </span>
                    <div>
                        <div class="fw-semibold" style="color:var(--slate-800)">Add queries</div>
                    </div>
                </div>
                @if ($lead)
                    {{-- These fields belong to the separate #<tab>-form (edit page, outside the lead form). --}}
                    @include('admin.queries.partials.query-rows', ['field' => 'queries', 'required' => true, 'formId' => $sourceDom . '-form', 'source' => $source])
                    <div class="d-flex justify-content-end mt-3">
                        <button type="submit" form="{{ $sourceDom }}-form" class="btn btn-primary jb-btn-tall">
                            <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" class="me-1"><path d="M12 5v14M5 12h14"/></svg>
                            Create Query
                        </button>
                    </div>
                @else
                    @include('admin.queries.partials.query-rows', ['field' => \App\Services\LeadQueryService::leadFormField($source), 'required' => false, 'source' => $source])
                @endif
            </div>
        @elseif ($queries->isEmpty())
            <div class="jb-tab-placeholder">
                <div class="fw-semibold" style="color:var(--slate-800)">No queries yet</div>
                <div class="jb-muted" style="font-size:var(--text-sm)">
                    {{ $lead ? 'Queries are raised by the reviewing role after checking the earlier roles\' work.' : 'Queries can be raised once the lead is saved and reaches the reviewing role.' }}
                </div>
            </div>
        @endif
    </div>
</div>
