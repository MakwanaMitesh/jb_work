{{--
    "Lead Tabs" on the Role form: the Lead tabs this role fills in. Users of the role then see only
    these tabs on the Create / Edit Lead pages, and when a lead is created (or a Rough Lead converted)
    one of them is chosen to work these tabs. A tab belongs to one role only.
    Also the role's place in the lead workflow (lead_step) and its deadline in days (sla_days): a lead
    goes to the roles one after another in step order, and each role's countdown starts when the lead
    reaches it. Expects $selectedTabs, $takenTabs ([tab key => other role's name]), $stepValue, $slaValue, $sendBackValue.
    allow_send_back: the role may temporarily send a lead back to an earlier role (LeadWorkflow::sendBack()).
--}}
<div class="jb-card p-4 p-sm-5 mb-4">
    <h3 class="jb-section-title mb-1">Lead Tabs</h3>
    <p class="jb-muted mb-3" style="font-size:var(--text-sm)">
        Tick the tabs this role fills in on a lead. Users of this role will see only these tabs. Leave all unticked for roles that don't work on leads.
    </p>
    @php
        $LT = \App\Support\LeadTabs::class;
        $tabChip = function (string $tabKey, string $label) use ($takenTabs, $selectedTabs) {
            return view('admin.roles.partials.lead-tab-chip', [
                'tabKey' => $tabKey,
                'label' => $label,
                'owner' => $takenTabs[$tabKey] ?? null,
                'checked' => in_array($tabKey, $selectedTabs, true),
                'placeholder' => \App\Support\LeadTabs::isPlaceholder($tabKey),
            ]);
        };
    @endphp
    <div class="d-flex flex-wrap gap-2 align-items-start">
        @foreach ($LT::topLevel() as $item)
            @if ($item['type'] === 'tab')
                {!! $tabChip($item['key'], $LT::label($item['key'])) !!}
            @else
                {{-- A group (DPR, Sanction): each sub-tab is its own tab and can go to a different role. --}}
                <div class="jb-tab-group-box">
                    <span class="jb-tab-group-title">{{ $LT::groupLabel($item['key']) }}</span>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach ($LT::childrenOf($item['key']) as $childKey)
                            {!! $tabChip($childKey, $LT::subLabel($childKey)) !!}
                        @endforeach
                    </div>
                </div>
            @endif
        @endforeach
    </div>
    <p class="jb-form-help m-0 mt-2"><span class="jb-badge jb-badge-xs jb-badge-amber">New</span> tabs have a name only for now; their fields will be added later.</p>
    <x-input-error-bs :messages="$errors->get('lead_tabs')" />

    <div class="row g-4 mt-1">
        <div class="col-12 col-md-4">
            <x-input-label-bs for="lead_step" value="Step Order" />
            <x-text-input-bs id="lead_step" type="number" min="1" name="lead_step" :value="$stepValue" placeholder="e.g. 1 (first), 2, 3…" />
            <x-input-error-bs :messages="$errors->get('lead_step')" />
            <p class="jb-form-help m-0 mt-1">The lead reaches roles in this order. Leave blank to put this role last.</p>
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs for="sla_days" value="Deadline (days)" />
            <x-text-input-bs id="sla_days" type="number" min="1" name="sla_days" :value="$slaValue" placeholder="e.g. 2 (leave blank for no deadline)" />
            <x-input-error-bs :messages="$errors->get('sla_days')" />
            <p class="jb-form-help m-0 mt-1">Days this role gets to complete its tabs, counted from when the lead reaches it.</p>
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs value="Temporary Send-Back" />
            <input type="hidden" name="allow_send_back" value="0">
            <label class="jb-check-tile d-flex align-items-start gap-2 mt-1" for="allow_send_back">
                <input type="checkbox" class="form-check-input m-0 mt-1" id="allow_send_back" name="allow_send_back" value="1" @checked($sendBackValue ?? false)>
                <span>
                    <span class="fw-semibold d-block">Can send a lead back to earlier roles</span>
                    <span class="jb-form-help d-block">For 1–12 hours, to get something fixed. This role's own deadline pauses until the lead comes back.</span>
                </span>
            </label>
        </div>
    </div>
</div>
