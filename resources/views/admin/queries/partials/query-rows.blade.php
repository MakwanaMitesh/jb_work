{{--
    Repeatable query cards: module (select), query status (Open / In Progress / Resolved pills) and
    description, with add / remove.
    Expects: $field (input name, e.g. "queries"), $required (bool: every card must be filled) and,
    optionally, $formId: the id of the <form> the fields belong to, when they sit inside another form
    (the Visit Query / File Submit tab is inside the lead form, but creates queries on their own),
    and $source: the tab the queries are raised from (LeadQuery::SOURCES; default Visit Query).
    With $formId, two tabs on one page share the field name "queries": only the tab the last
    submit came from (old('source')) gets its rows and errors back.
--}}
@php
    use App\Models\LeadQuery;
    $source = $source ?? LeadQuery::SOURCE_VISIT_QUERY;
    $moduleOptions = \App\Services\LeadQueryService::moduleOptions($source);
    $formAttr = isset($formId) && $formId ? 'form=' . $formId : '';
    $ownsOld = ! (isset($formId) && $formId) || old('source', LeadQuery::SOURCE_VISIT_QUERY) === $source;
    $fieldErrors = fn (string $key) => $ownsOld ? $errors->get($key) : [];
    $rows = ($ownsOld ? old($field) : null) ?: [['module' => '', 'description' => '', 'status' => LeadQuery::STATUS_OPEN]];
    $statusTone = [
        LeadQuery::STATUS_OPEN => 'is-open',
        LeadQuery::STATUS_IN_PROGRESS => 'is-progress',
        LeadQuery::STATUS_RESOLVED => 'is-resolved',
    ];
@endphp
<div class="jb-qr" data-query-repeater data-field="{{ $field }}">
    <div class="jb-qr-list" data-query-rows>
        @foreach (array_values($rows) as $i => $row)
            @php $rowStatus = $row['status'] ?? LeadQuery::STATUS_OPEN; @endphp
            <div class="jb-qr-card" data-query-row>
                <div class="jb-qr-head">
                    <span class="jb-qr-num" data-query-num>{{ $i + 1 }}</span>
                    <span class="jb-qr-title">Query <span data-query-num-text>{{ $i + 1 }}</span></span>
                    <button type="button" class="jb-qr-remove" data-remove-query-row title="Remove this query" aria-label="Remove this query">
                        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m3 0-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/></svg>
                        <span>Remove</span>
                    </button>
                </div>

                <div class="jb-qr-body">
                    <div class="row g-3">
                        <div class="col-12 col-lg-6">
                            <label class="jb-qr-label">Module @if ($required)<span class="text-danger">*</span>@endif</label>
                            <select name="{{ $field }}[{{ $i }}][module]" {{ $formAttr }} class="form-select" @required($required)>
                                <option value="">Select the module with the issue…</option>
                                @foreach ($moduleOptions as $group => $options)
                                    <optgroup label="{{ $group }}">
                                        @foreach ($options as $key => $label)
                                            <option value="{{ $key }}" @selected(($row['module'] ?? '') === $key)>{{ $label }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </select>
                            <x-input-error-bs :messages="$fieldErrors($field . '.' . $i . '.module')" />
                        </div>
                        <div class="col-12 col-lg-6">
                            <span class="jb-qr-label">Query Status</span>
                            <div class="jb-qr-status-group" role="radiogroup" aria-label="Query status">
                                @foreach (LeadQuery::STATUSES as $value => $label)
                                    <label class="jb-qr-status {{ $statusTone[$value] }}">
                                        <input type="radio" name="{{ $field }}[{{ $i }}][status]" {{ $formAttr }} value="{{ $value }}" @checked($rowStatus === $value)>
                                        <span class="jb-qr-dot"></span>{{ $label }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="jb-qr-label">Description @if ($required)<span class="text-danger">*</span>@endif</label>
                            <textarea name="{{ $field }}[{{ $i }}][description]" {{ $formAttr }} rows="3" maxlength="2000" class="form-control jb-qr-textarea" @required($required) placeholder="Describe what is wrong or missing, and what should be corrected…">{{ $row['description'] ?? '' }}</textarea>
                            <x-input-error-bs :messages="$fieldErrors($field . '.' . $i . '.description')" />
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <button type="button" class="jb-qr-add" data-add-query-row>
        <svg width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
        Add another query
    </button>
</div>

@once
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('[data-query-repeater]').forEach((repeater) => {
                const field = repeater.dataset.field;
                const list = repeater.querySelector('[data-query-rows]');
                let next = list.querySelectorAll('[data-query-row]').length;
                const pattern = new RegExp('^' + field + '\\[\\d+\\]');

                // Number the cards 1..n and hide "Remove" when only one is left.
                const refresh = () => {
                    const rows = list.querySelectorAll('[data-query-row]');
                    rows.forEach((row, i) => {
                        row.querySelector('[data-query-num]').textContent = i + 1;
                        row.querySelector('[data-query-num-text]').textContent = i + 1;
                        row.querySelector('[data-remove-query-row]').hidden = rows.length === 1;
                    });
                };

                repeater.querySelector('[data-add-query-row]').addEventListener('click', () => {
                    const row = list.querySelector('[data-query-row]').cloneNode(true);
                    row.querySelectorAll('[name]').forEach((el) => {
                        el.name = el.name.replace(pattern, `${field}[${next}]`);
                        if (el.type === 'radio') {
                            el.checked = el.value === 'open';
                        } else {
                            el.value = '';
                        }
                    });
                    row.querySelectorAll('.jb-form-error').forEach((el) => el.remove());
                    next++;
                    list.appendChild(row);
                    refresh();
                    row.querySelector('select').focus();
                });

                list.addEventListener('click', (e) => {
                    const btn = e.target.closest('[data-remove-query-row]');
                    if (!btn) return;
                    btn.closest('[data-query-row]').remove();
                    refresh();
                });

                refresh();
            });
        });
    </script>
@endonce
