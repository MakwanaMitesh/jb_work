<x-admin-bootstrap-layout :title="'Convert — ' . $roughLead->full_name">
    <div class="mb-4">
        <nav class="jb-breadcrumb">
            <a href="{{ route('admin.rough-leads.index') }}">Rough Leads</a>
            <svg width="14" height="14" viewBox="0 0 20 20" fill="currentColor" style="opacity:.6"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" /></svg>
            <span class="current">Convert to Main Lead</span>
        </nav>
        <div class="d-flex align-items-center gap-3">
            <a href="{{ route('admin.rough-leads.show', $roughLead) }}" class="jb-back-btn">
                <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h1 class="jb-page-title">Convert to Main Lead</h1>
        </div>
    </div>

    @if (session('error'))
        <div class="jb-alert jb-alert-danger fw-medium mb-4">{{ session('error') }}</div>
    @endif

    <div class="jb-card p-4 mb-4">
        <div class="row g-3">
            <div class="col-6 col-md-3">
                <span class="jb-detail-label">Customer</span>
                <span class="jb-detail-value">{{ $roughLead->full_name }}</span>
            </div>
            <div class="col-6 col-md-3">
                <span class="jb-detail-label">Mobile</span>
                <span class="jb-detail-value">{{ $roughLead->mobile_number ?: '—' }}</span>
            </div>
            <div class="col-6 col-md-3">
                <span class="jb-detail-label">City</span>
                <span class="jb-detail-value">{{ $roughLead->city?->name ?: '—' }}</span>
            </div>
            <div class="col-6 col-md-3">
                <span class="jb-detail-label">Requirement</span>
                <span class="jb-detail-value">{{ $roughLead->loan_requirement ?: '—' }}</span>
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.rough-leads.convert', $roughLead) }}"
        onsubmit="return confirm('Convert this Rough Lead into a Main Lead with these employees? This cannot be undone.');">
        @csrf

        @include('admin.leads.partials.role-assignment-picker')

        @unless ($assignmentPanel['configured'])
            <div class="jb-alert jb-alert-info mb-4">
                No role has lead tabs yet, so there is nobody to assign. Tick tabs on a role under Employee Roles to use per-role assignment.
            </div>
        @endunless

        <div class="jb-card p-4 mb-4">
            <x-input-label-bs for="remarks" value="Remarks (optional)" />
            <x-text-input-bs id="remarks" type="text" name="remarks" :value="old('remarks')" maxlength="1000" placeholder="Anything the team should know" />
        </div>

        <div class="d-flex align-items-center gap-3">
            <x-primary-button-bs>Convert to Main Lead</x-primary-button-bs>
            <a href="{{ route('admin.rough-leads.show', $roughLead) }}" class="btn btn-secondary jb-btn-tall">Cancel</a>
        </div>
    </form>
</x-admin-bootstrap-layout>
