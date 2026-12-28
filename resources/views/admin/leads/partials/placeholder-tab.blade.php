{{--
    Panel for a Lead tab that so far has only a name (LeadTabs::PLACEHOLDERS) — its fields are
    still to be defined. Expects $tabKey. The panel id follows the tab's dom name like every other
    tab ("{dom}-panel"), so switchTab(), #anchors and role/permission gating already work for it.
--}}
@php
    $LT = \App\Support\LeadTabs::class;
    $dom = $LT::dom($tabKey);
    $group = $LT::groupOf($tabKey);
@endphp
<div id="{{ $dom }}-panel" class="tab-panel jb-hidden">
    <div class="d-flex flex-column gap-4">
        <div class="border-bottom pb-3">
            <h3 class="jb-section-title mb-1">
                @if ($group)
                    <span class="jb-muted fw-normal">{{ $LT::groupLabel($group) }} /</span>
                @endif
                {{ $LT::label($tabKey) }}
            </h3>
            <p class="jb-muted m-0" style="font-size:var(--text-sm)">This section is ready in the lead workflow and can already be assigned to a role.</p>
        </div>

        <div class="jb-tab-placeholder">
            <span class="jb-tab-placeholder-icon">
                <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2M12 11v6M9 14h6"/></svg>
            </span>
            <div class="fw-semibold" style="color:var(--slate-800)">{{ $LT::label($tabKey) }} fields coming soon</div>
            <div class="jb-muted" style="font-size:var(--text-sm)">The fields for this tab haven't been defined yet.</div>
        </div>
    </div>
</div>
