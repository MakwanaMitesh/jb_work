<x-admin-bootstrap-layout :title="'Edit Lead — ' . $lead->name">
    <div class="mb-4">
        <!-- Breadcrumbs -->
        <nav class="jb-breadcrumb">
            <a href="{{ route('admin.leads.index') }}">Leads</a>
            <svg width="14" height="14" style="opacity:.6" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" /></svg>
            <span class="current">Edit</span>
        </nav>
        <div class="d-flex align-items-center gap-3">
            <a href="{{ route('admin.leads.index') }}" class="jb-back-btn">
                <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <h1 class="jb-page-title">Edit Lead</h1>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.leads.update', $lead) }}" enctype="multipart/form-data">
        @csrf
        @method('PUT')

        @include('admin.leads._form', ['lead' => $lead])

        @php
            $steps = $canWorkOnLead ? app(\App\Services\LeadWorkflow::class)->stepTabs(auth()->user(), $lead) : null;
            // The employee's step bar carries Submit; an admin keeps Save changes and the section's Submit.
            $employeeSteps = $steps && ! $steps['admin'];
        @endphp

        <div class="mt-4">
            @include('admin.leads.partials.role-assignments', ['inForm' => true, 'hideSubmit' => $employeeSteps])
        </div>

        @if ($steps)
            @include('admin.leads.partials.step-actions', ['steps' => $steps, 'lead' => $lead, 'assignmentPanel' => $assignmentPanel])
        @endif

        <div class="d-flex flex-wrap align-items-center gap-3">
            @if ($canWorkOnLead && ! $employeeSteps)
                <x-primary-button-bs>Save changes</x-primary-button-bs>
            @endif
            @if ($canWorkOnLead)
                <button type="submit" name="workflow_action" value="draft" class="btn btn-outline-primary jb-btn-tall" formnovalidate>
                    Save as Draft
                </button>
            @endif
            <a href="{{ route('admin.leads.index') }}" class="btn btn-secondary jb-btn-tall">
                {{ $canWorkOnLead ? 'Cancel' : 'Back' }}
            </a>
        </div>
    </form>

    {{-- Visit Query's / File Submit's "Create Query": own forms (forms can't nest); each tab's fields point at its form. --}}
    @foreach (app(\App\Services\LeadQueryService::class)->raisableSources(auth()->user(), $lead) as $querySource => $querySourceLabel)
        <form method="POST" action="{{ route('admin.queries.store', $lead) }}" id="{{ \App\Support\LeadTabs::dom($querySource) }}-form" class="d-none">
            @csrf
            <input type="hidden" name="return_to" value="lead">
            <input type="hidden" name="source" value="{{ $querySource }}">
        </form>
    @endforeach

    @include('admin.leads.partials.application-form-forms', ['lead' => $lead])
</x-admin-bootstrap-layout>
