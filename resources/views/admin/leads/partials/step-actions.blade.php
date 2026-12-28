{{--
    Bottom buttons of the lead form for the employee working the lead's current role (or creating
    it as the first role): every tab of their role but the last gets "Save & Next" (saves, then
    opens their next tab); the last one gets "Save & Transfer to Next Role" with remarks.
    Expects $steps (LeadWorkflow::stepTabs()), $lead (null on Create) and, on Edit, $assignmentPanel.
--}}
@php
    $adminSteps = $steps['admin'] ?? false;
    $ap = $assignmentPanel ?? null;
    $sentBack = $ap['sentBack'] ?? false;
    $next = $adminSteps ? null : ($ap['next'] ?? app(\App\Services\LeadWorkflow::class)->nextRole($steps['role']));
    $nextUser = $ap['nextAssignee'] ?? null;
    $isLastRole = ! $adminSteps && ! $next;
    $transferLabel = match (true) {
        $adminSteps => '',
        $sentBack => 'Save & Return to ' . $next->name,
        $isLastRole => 'Save & Complete',
        default => ($lead ? 'Save' : 'Create') . ' & Transfer to Next Role',
    };
    $confirm = match (true) {
        $adminSteps => '',
        $isLastRole => 'Save and complete this lead\'s workflow?',
        default => ($sentBack ? 'Save and return this lead to ' : 'Save and transfer this lead to ')
            . ($nextUser?->name ? $nextUser->name . ' (' . $next->name . ')' : $next->name) . '? You will no longer be able to edit it.',
    };
    $stepTitle = $adminSteps ? 'All tabs' : $steps['role']->name;
@endphp

<input type="hidden" name="next_tab" value="" data-next-tab-input>
@unless ($adminSteps)
    <input type="hidden" name="submit_role_id" value="{{ $steps['role']->id }}">
@endunless

<div class="jb-card mb-4 jb-step-bar" data-step-bar data-steps='@json(collect($steps['tabs'])->map(fn ($t) => ['id' => $t['dom'] . '-tab', 'label' => $t['label']])->values())'>
    <div class="d-flex flex-wrap align-items-center gap-3 p-3 p-md-4">
        <div class="me-auto">
            <div class="jb-muted" style="font-size:var(--text-xs)">{{ $stepTitle }} · step <span data-step-index>1</span> of {{ count($steps['tabs']) }}</div>
            <div class="fw-semibold" data-step-current>{{ $steps['tabs'][0]['label'] }}</div>
        </div>

        {{-- Not the last tab: save and move on. --}}
        <button type="submit" name="workflow_action" value="draft" formnovalidate class="btn btn-primary jb-btn-tall" data-step-next>
            Save &amp; Next: <span data-step-next-label></span> →
        </button>

        {{-- Last tab: save and hand the lead to the next role (employees only). --}}
        @unless ($adminSteps)
            <div class="d-flex flex-wrap align-items-center gap-2 jb-hidden" data-step-transfer>
                <input type="text" name="submit_remarks" maxlength="1000" class="form-control" style="width:18rem"
                    placeholder="Remarks for {{ $isLastRole ? 'the record' : ($nextUser?->name ?? $next->name) }} (optional)">
                <button type="submit" name="workflow_action" value="submit" class="btn btn-success jb-btn-tall"
                    onclick="return confirm(@js($confirm))">
                    {{ $transferLabel }}
                </button>
            </div>
        @endunless
    </div>
    @unless ($adminSteps)
        <div class="px-3 px-md-4 pb-3 jb-form-help m-0 jb-hidden" data-step-transfer-help>
            @if ($isLastRole)
                This is your last tab — submitting completes the lead.
            @else
                Next: <strong>{{ $next->name }}</strong>{{ $nextUser ? ' → ' . $nextUser->name : '' }}.
            @endif
            All of {{ $steps['role']->name }}'s tabs must be <strong>Completed</strong> first; your changes are saved before that is checked.
        </div>
    @endunless
</div>

<script>
    (function () {
        const bar = document.querySelector('[data-step-bar]');
        const steps = JSON.parse(bar.dataset.steps);
        const nextInput = document.querySelector('[data-next-tab-input]');
        const nextBtn = bar.querySelector('[data-step-next]');

        function activeTabId() {
            const sub = document.querySelector('.jb-subtab-btn.active');
            if (sub) return sub.id;
            return document.querySelector('.jb-tab-btn.active:not([data-group-btn])')?.id ?? null;
        }

        function update() {
            let i = steps.findIndex((s) => s.id === activeTabId());
            if (i < 0) i = 0;
            const last = i === steps.length - 1;
            bar.querySelector('[data-step-index]').textContent = i + 1;
            bar.querySelector('[data-step-current]').textContent = steps[i].label;
            nextBtn.classList.toggle('jb-hidden', last);
            bar.querySelector('[data-step-transfer]')?.classList.toggle('jb-hidden', !last);
            bar.querySelector('[data-step-transfer-help]')?.classList.toggle('jb-hidden', !last);
            if (!last) {
                bar.querySelector('[data-step-next-label]').textContent = steps[i + 1].label;
                nextBtn.dataset.target = steps[i + 1].id;
            }
        }

        // "Save & Next" tells the server which tab to reopen after saving.
        nextBtn.addEventListener('click', () => { nextInput.value = nextBtn.dataset.target || ''; });

        // Follow every tab change, however it happens (tab bar, in-tab buttons, #links).
        const original = window.switchTab;
        window.switchTab = function (tabId, panelId) {
            original(tabId, panelId);
            update();
        };
        document.addEventListener('DOMContentLoaded', update);
    })();
</script>
