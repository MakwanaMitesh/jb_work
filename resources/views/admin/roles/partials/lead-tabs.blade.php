{{--
    "Lead Tabs" on the Role form: the Lead tabs this role fills in. Users of the role then see only
    these tabs on the Create / Edit Lead pages, and when a lead is created (or a Rough Lead converted)
    one of them is chosen to work these tabs. A tab belongs to one role only.
    Also the role's place in the lead workflow (lead_step) and its deadline in days (sla_days): a lead
    goes to the roles one after another in step order, and each role's countdown starts when the lead
    reaches it. Expects $selectedTabs, $takenTabs ([tab key => other role's name]), $stepValue, $slaValue.
--}}
<div class="jb-card p-4 p-sm-5 mb-4">
    <h3 class="jb-section-title mb-1">Lead Tabs</h3>
    <p class="jb-muted mb-3" style="font-size:var(--text-sm)">
        Tick the tabs this role fills in on a lead. Users of this role will see only these tabs. Leave all unticked for roles that don't work on leads.
    </p>
    <div class="d-flex flex-wrap gap-2">
        @foreach (\App\Support\LeadTabs::TABS as $tabKey => $tab)
            @php $owner = $takenTabs[$tabKey] ?? null; @endphp
            <label class="jb-perm-chip" @if ($owner) title="Already assigned to the {{ $owner }} role" style="opacity:.5;cursor:not-allowed" @endif>
                <input type="checkbox" class="form-check-input m-0" name="lead_tabs[]" value="{{ $tabKey }}"
                    @checked(in_array($tabKey, $selectedTabs, true)) @disabled($owner)>
                <span>{{ $tab['label'] }}</span>
                @if ($owner)<span class="jb-muted" style="font-size:var(--text-xs)">({{ $owner }})</span>@endif
            </label>
        @endforeach
    </div>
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
    </div>
</div>
