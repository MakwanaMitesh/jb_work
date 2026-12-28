<x-admin-bootstrap-layout title="Deleted Leads" :white-bg="true">
    <div class="mb-4">
        <nav class="jb-breadcrumb">
            <a href="{{ route('admin.leads.index') }}">Leads</a>
            <svg width="14" height="14" viewBox="0 0 20 20" fill="currentColor" style="opacity:.6"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" /></svg>
            <span class="current">Deleted</span>
        </nav>
        <h1 class="jb-page-title">Deleted Leads</h1>
        <p class="jb-muted mb-0">A deleted lead is only hidden: its documents, generated reports, queries and history are kept, and Restore brings it back exactly as it was.</p>
    </div>

    <div class="jb-card mb-4">
        <form method="GET" class="jb-card-header d-flex justify-content-end m-0">
            <input type="text" name="search" value="{{ request('search') }}" class="form-control form-control-sm" style="max-width:16rem" placeholder="Search name or mobile">
        </form>
        <div class="table-responsive">
            <table class="jb-table">
                <thead>
                    <tr>
                        <th>Lead</th>
                        <th>Mobile</th>
                        <th>Deleted</th>
                        <th>Reason</th>
                        <th class="text-center">Documents</th>
                        <th class="text-center">Queries</th>
                        <th class="text-end"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($leads as $lead)
                        <tr>
                            <td class="jb-cell-strong">{{ $lead->name }} <span class="jb-muted">#{{ $lead->id }}</span></td>
                            <td>{{ $lead->mobile_number }}</td>
                            <td>
                                {{ $lead->deleted_at?->format('d M Y, h:i A') }}
                                <div class="jb-muted">by {{ $lead->deletedBy?->name ?? '—' }}</div>
                            </td>
                            <td style="white-space:normal;min-width:14rem">{{ $lead->delete_reason ?: '—' }}</td>
                            <td class="text-center">{{ $lead->lead_documents_count }}</td>
                            <td class="text-center">{{ $lead->queries_count }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('admin.leads.restore', $lead->id) }}" onsubmit="return confirm('Restore this lead?')">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Restore</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center py-5 jb-muted">No deleted leads.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-3 pb-3">
            <x-pagination-bar-bs :paginator="$leads" label="deleted leads" />
        </div>
    </div>
</x-admin-bootstrap-layout>
