{{--
    Disbursement tab on the lead form: one card per payment (UTR number, date & time, amount,
    vendor name, vendor GSTIN, quotation file). Saved with the lead form's Create / Update button
    (LeadDisbursementService::saveFromRequest()); removing a card and saving deletes that row.
    Quotation preview uses the shared [data-doc-preview] modal in _form.blade.php.
--}}
@php
    use App\Services\LeadDisbursementService as DS;
    $dsReadonly = ($leadTabs['disbursement'] ?? null) === 'view';
    $saved = $lead ? $lead->disbursements->keyBy('id') : collect();

    // After a failed validation, show what was submitted; otherwise the saved rows.
    if (is_array(old(DS::FIELD))) {
        $dsRows = collect(old(DS::FIELD))->map(fn ($r) => (array) $r);
    } else {
        $dsRows = $saved->values()->map(fn ($d) => [
            'id' => $d->id,
            'utr_number' => $d->utr_number,
            'disbursed_at' => $d->disbursed_at?->format('Y-m-d\TH:i'),
            'amount' => $d->amount,
            'vendor_name' => $d->vendor_name,
            'vendor_gst_number' => $d->vendor_gst_number,
        ]);
    }
    if ($dsRows->isEmpty() && ! $dsReadonly) {
        $dsRows = collect([[]]);
    }
    $dsTotal = $saved->sum('amount');
    $dsNextKey = ($dsRows->keys()->filter(fn ($k) => is_numeric($k))->max() ?? -1) + 1;
    $quoteUrl = fn ($d, $inline = false) => route('admin.leads.disbursements.quotation', array_filter([$lead, $d, 'inline' => $inline ? 1 : null]));
    $acceptQuote = implode(',', array_map(fn ($e) => '.'.$e, DS::QUOTATION_MIMES));
@endphp
<div id="disbursement-panel" class="tab-panel jb-hidden" @if ($dsReadonly) data-readonly @endif>
    <div class="d-flex flex-column gap-4">
        <div class="border-bottom pb-3 d-flex flex-wrap justify-content-between align-items-end gap-2">
            <div>
                <h3 class="jb-section-title mb-1">Disbursement</h3>
                <p class="jb-muted m-0" style="font-size:var(--text-sm)">Record each payment released for this lead. Changes are saved when you save the lead.</p>
            </div>
            @if ($saved->isNotEmpty())
                <div class="text-end">
                    <div class="jb-muted" style="font-size:var(--text-xs)">Total disbursed ({{ $saved->count() }} {{ Str::plural('payment', $saved->count()) }})</div>
                    <div class="fw-bold" style="font-size:var(--text-lg);color:var(--slate-900)">₹ {{ number_format((float) $dsTotal, 2) }}</div>
                </div>
            @endif
        </div>

        <input type="hidden" name="{{ DS::PRESENT_FIELD }}" value="1">

        @if ($dsRows->isEmpty())
            <div class="jb-muted" style="font-size:var(--text-sm)">No disbursements recorded.</div>
        @endif

        <div class="d-flex flex-column gap-3" id="disbursement-rows">
            @foreach ($dsRows as $key => $row)
                @php
                    $model = isset($row['id']) ? $saved->get((int) $row['id']) : null;
                    $err = fn ($field) => $errors->get(DS::FIELD.".{$key}.{$field}");
                @endphp
                @include('admin.leads.partials.disbursement-row', compact('key', 'row', 'model', 'err', 'quoteUrl', 'acceptQuote', 'dsReadonly'))
            @endforeach
        </div>

        @unless ($dsReadonly)
            <div>
                <button type="button" class="btn btn-outline-primary btn-sm" id="add-disbursement-btn">+ Add Disbursement</button>
            </div>
            <template id="disbursement-row-template">
                @include('admin.leads.partials.disbursement-row', ['key' => '__KEY__', 'row' => [], 'model' => null, 'err' => fn () => [], 'quoteUrl' => $quoteUrl, 'acceptQuote' => $acceptQuote, 'dsReadonly' => false])
            </template>
        @endunless
        <x-input-error-bs :messages="$errors->get(DS::FIELD)" />
    </div>
</div>

<style>
    .ds-card { border:1px solid var(--slate-200, #e2e8f0); border-radius:.75rem; background:#fff; padding:1rem 1.25rem; }
    .ds-card-head { display:flex; align-items:center; justify-content:space-between; margin-bottom:.75rem; }
    .ds-quote { display:flex; align-items:center; gap:.5rem; flex-wrap:wrap; font-size:var(--text-sm); }
</style>

<script>
(function () {
    const panel = document.getElementById('disbursement-panel');
    if (!panel) return;
    const list = document.getElementById('disbursement-rows');
    let nextKey = {{ $dsNextKey }};

    const renumber = () => list.querySelectorAll('[data-ds-number]').forEach((el, i) => { el.textContent = i + 1; });
    renumber();

    document.getElementById('add-disbursement-btn')?.addEventListener('click', () => {
        const tpl = document.getElementById('disbursement-row-template');
        const html = tpl.innerHTML.replaceAll('__KEY__', String(nextKey++));
        list.insertAdjacentHTML('beforeend', html);
        renumber();
        list.lastElementChild?.querySelector('input')?.focus();
    });

    panel.addEventListener('click', (e) => {
        const remove = e.target.closest('[data-ds-remove]');
        if (remove) {
            const card = remove.closest('.ds-card');
            const saved = card.querySelector('input[name$="[id]"]')?.value;
            if (saved && !confirm('Remove this disbursement? It is deleted when you save the lead.')) return;
            card.remove();
            renumber();
            return;
        }

        const removeQuote = e.target.closest('[data-ds-remove-quote]');
        if (removeQuote) {
            const box = removeQuote.closest('[data-ds-quote]');
            box.querySelector('[data-ds-quote-saved]')?.classList.add('jb-hidden');
            const flag = box.querySelector('input[name$="[remove_quotation]"]');
            if (flag) flag.value = '1';
            return;
        }

        const preview = e.target.closest('[data-ds-quote-preview]');
        if (preview) {
            const input = preview.closest('[data-ds-quote]').querySelector('input[type="file"]');
            const file = input?.files?.[0];
            if (!file) return;
            if (preview._url) URL.revokeObjectURL(preview._url);
            preview._url = URL.createObjectURL(file);
            openDocPreview({ url: preview._url, mime: file.type, name: file.name });
        }
    });

    panel.addEventListener('change', (e) => {
        const input = e.target;
        if (input.type === 'file' && input.closest('[data-ds-quote]')) {
            const box = input.closest('[data-ds-quote]');
            const picked = box.querySelector('[data-ds-quote-picked]');
            const file = input.files[0];
            picked.classList.toggle('jb-hidden', !file);
            picked.querySelector('[data-ds-quote-name]').textContent = file ? file.name : '';
            if (file) box.querySelector('[data-ds-quote-saved]')?.classList.add('jb-hidden');
        }
        if (input.matches('input[name$="[vendor_gst_number]"], input[name$="[utr_number]"]')) {
            input.value = input.value.toUpperCase().trim();
        }
    });
})();
</script>
