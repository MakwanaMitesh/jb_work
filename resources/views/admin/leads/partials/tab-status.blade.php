{{-- Completion dot on a Lead tab button, for the tabs the lead's current workflow stage must complete. Expects $tabKey and $tabProgress (from _form). --}}
@if (isset($tabProgress) && $tabProgress->has($tabKey))
    @php
        $tabState = $tabProgress[$tabKey]['status'];
        $tabStyle = \App\Services\LeadWorkflow::tabStatusStyle($tabState);
        [$tabDot, $tabStateLabel] = [$tabStyle['dot'], $tabStyle['label']];
    @endphp
    <span class="jb-dot {{ $tabDot }}" title="{{ $tabStateLabel }}" aria-label="{{ $tabStateLabel }}"></span>
@endif
