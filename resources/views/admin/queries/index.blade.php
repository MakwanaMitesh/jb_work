<x-admin-bootstrap-layout title="Query">
    <div class="mb-4">
        <nav class="jb-breadcrumb">
            <span class="current">Query</span>
        </nav>
        <h1 class="jb-page-title">Query</h1>
        <p class="m-0 mt-1" style="font-size:var(--text-sm);color:var(--slate-500)">Leads that have queries — issues found while checking a lead, to be fixed by the role that owns that tab.</p>
    </div>

    <div class="row g-3 mb-4">
        @foreach ([
            ['Leads with queries', $totals['leads'], 'var(--primary-600)'],
            ['Open', $totals['open'], 'var(--rose-600)'],
            ['In Progress', $totals['in_progress'], 'var(--amber-600)'],
            ['Resolved', $totals['resolved'], 'var(--emerald-600)'],
        ] as [$label, $value, $color])
            <div class="col-6 col-xl-3">
                <div class="jb-stat-tile h-100 p-3">
                    <span class="jb-stat-label">{{ $label }}</span>
                    <span class="d-block fw-bold mt-2" style="font-size:var(--text-2xl);color:{{ $color }}">{{ $value }}</span>
                </div>
            </div>
        @endforeach
    </div>

    <div class="jb-card overflow-hidden">
        <div class="jb-card-header">
            <form action="{{ route('admin.queries.index') }}" method="GET" class="d-flex flex-wrap align-items-center gap-3">
                <div class="jb-search">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color:var(--slate-400);flex-shrink:0"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    <input type="text" name="search" value="{{ request('search') }}" placeholder="Search by lead name or mobile...">
                </div>
                <select name="status" onchange="this.form.submit()" class="form-select form-select-sm" style="width:auto">
                    <option value="">All queries</option>
                    <option value="unresolved" @selected(request('status') === 'unresolved')>Has unresolved (Open / In Progress)</option>
                    @foreach (\App\Models\LeadQuery::STATUSES as $value => $label)
                        <option value="{{ $value }}" @selected(request('status') === $value)>Has {{ $label }}</option>
                    @endforeach
                </select>
                @if (request()->anyFilled(['search', 'status']))
                    <a href="{{ route('admin.queries.index') }}" class="jb-file-link-muted fw-medium">Clear</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="jb-table jb-table-compact">
                <thead>
                    <tr>
                        <th>Lead</th>
                        <th>Now with</th>
                        <th class="text-center">Open</th>
                        <th class="text-center">In Progress</th>
                        <th class="text-center">Resolved</th>
                        <th class="text-center">Total</th>
                        <th>Last update</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($leads as $lead)
                        <tr>
                            <td>
                                <a href="{{ route('admin.queries.show', $lead) }}" class="jb-lead-link fw-semibold">{{ $lead->name }}</a>
                                <div class="jb-muted" style="font-size:var(--text-xs)">#{{ $lead->id }} · {{ $lead->mobile_number }}</div>
                            </td>
                            <td>
                                @if ($lead->workflow_completed_at)
                                    <span class="jb-badge jb-badge-sm jb-badge-emerald">All roles done</span>
                                @else
                                    {{ $lead->currentRole?->name ?? '—' }}
                                @endif
                            </td>
                            <td class="text-center">
                                @if ($lead->query_counts['open'])<span class="jb-badge jb-badge-sm jb-badge-rose">{{ $lead->query_counts['open'] }}</span>@else<span class="jb-muted">0</span>@endif
                            </td>
                            <td class="text-center">
                                @if ($lead->query_counts['in_progress'])<span class="jb-badge jb-badge-sm jb-badge-amber">{{ $lead->query_counts['in_progress'] }}</span>@else<span class="jb-muted">0</span>@endif
                            </td>
                            <td class="text-center">
                                @if ($lead->query_counts['resolved'])<span class="jb-badge jb-badge-sm jb-badge-emerald">{{ $lead->query_counts['resolved'] }}</span>@else<span class="jb-muted">0</span>@endif
                            </td>
                            <td class="text-center fw-semibold">{{ $lead->query_counts['total'] }}</td>
                            <td class="text-nowrap">{{ $lead->query_last_at ? \Illuminate\Support\Carbon::parse($lead->query_last_at)->format('d M Y, h:i A') : '—' }}</td>
                            <td class="text-end">
                                <a href="{{ route('admin.queries.show', $lead) }}" class="btn btn-sm btn-outline-primary">View queries</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-5" style="color:var(--slate-400)">
                                {{ request()->anyFilled(['search', 'status']) ? 'No leads match your filters.' : 'No queries yet. Leads with queries will show here.' }}
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-3 pb-3">
            <x-pagination-bar-bs :paginator="$leads" label="leads" />
        </div>
    </div>
</x-admin-bootstrap-layout>
