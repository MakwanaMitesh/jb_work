{{--
    One disbursement card. Expects $key (array key in disbursements[...]), $row (field values),
    $model (saved LeadDisbursement or null), $err (fn(field) => error messages), $quoteUrl,
    $acceptQuote and $dsReadonly. Also used, with $key '__KEY__', as the "Add" template.
--}}
@php
    $n = "disbursements[{$key}]";
    $idp = "ds_{$key}_";
@endphp
<div class="ds-card">
    <div class="ds-card-head">
        <div class="fw-semibold" style="font-size:var(--text-sm);color:var(--slate-800)">Disbursement #<span data-ds-number></span></div>
        @unless ($dsReadonly)
            <button type="button" class="btn btn-link btn-sm text-danger p-0" data-ds-remove>Remove</button>
        @endunless
    </div>

    @if (! empty($row['id']))
        <input type="hidden" name="{{ $n }}[id]" value="{{ $row['id'] }}">
    @endif

    <div class="row g-3">
        <div class="col-12 col-md-4">
            <x-input-label-bs for="{{ $idp }}utr" value="Transaction No. (UTR)" :required="true" />
            <x-text-input-bs id="{{ $idp }}utr" type="text" name="{{ $n }}[utr_number]" :value="$row['utr_number'] ?? ''" maxlength="50" placeholder="e.g. SBIN124350012345" class="jb-input-upper" />
            <x-input-error-bs :messages="$err('utr_number')" />
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs for="{{ $idp }}at" value="Date & Time" :required="true" />
            <x-text-input-bs id="{{ $idp }}at" type="datetime-local" name="{{ $n }}[disbursed_at]" :value="$row['disbursed_at'] ?? ''" />
            <x-input-error-bs :messages="$err('disbursed_at')" />
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs for="{{ $idp }}amount" value="Amount (₹)" :required="true" />
            <x-text-input-bs id="{{ $idp }}amount" type="number" name="{{ $n }}[amount]" :value="$row['amount'] ?? ''" min="0.01" step="0.01" placeholder="0.00" />
            <x-input-error-bs :messages="$err('amount')" />
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs for="{{ $idp }}vendor" value="Vendor Name" />
            <x-text-input-bs id="{{ $idp }}vendor" type="text" name="{{ $n }}[vendor_name]" :value="$row['vendor_name'] ?? ''" maxlength="150" placeholder="Vendor / supplier name" />
            <x-input-error-bs :messages="$err('vendor_name')" />
        </div>
        <div class="col-12 col-md-4">
            <x-input-label-bs for="{{ $idp }}gst" value="Vendor GST Number" />
            <x-text-input-bs id="{{ $idp }}gst" type="text" name="{{ $n }}[vendor_gst_number]" :value="$row['vendor_gst_number'] ?? ''" maxlength="15" placeholder="e.g. 24ABCDE1234F1Z5" class="jb-input-upper" />
            <x-input-error-bs :messages="$err('vendor_gst_number')" />
        </div>
        <div class="col-12 col-md-4" data-ds-quote>
            <x-input-label-bs value="Quotation" />
            <input type="hidden" name="{{ $n }}[remove_quotation]" value="0">

            @if ($model && $model->hasQuotation())
                <div class="ds-quote mb-2" data-ds-quote-saved>
                    <span class="text-truncate fw-semibold" style="max-width:12rem" title="{{ $model->quotation_original_name }}">{{ $model->quotation_original_name }}</span>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-doc-preview
                        data-url="{{ $quoteUrl($model, true) }}" data-download-url="{{ $quoteUrl($model) }}"
                        data-mime="{{ $model->quotation_mime_type }}" data-name="{{ $model->quotation_original_name }}">Preview</button>
                    <a href="{{ $quoteUrl($model) }}" class="btn btn-outline-secondary btn-sm">Download</a>
                    @unless ($dsReadonly)
                        <button type="button" class="btn btn-link btn-sm text-danger p-0" data-ds-remove-quote>Remove</button>
                    @endunless
                </div>
            @endif

            @unless ($dsReadonly)
                <label class="btn btn-outline-secondary btn-sm mb-0">
                    <input type="file" name="{{ $n }}[quotation]" accept="{{ $acceptQuote }}" class="jb-hidden">
                    {{ $model && $model->hasQuotation() ? 'Replace Quotation' : 'Upload Quotation' }}
                </label>
                <div class="ds-quote mt-1 jb-hidden" data-ds-quote-picked>
                    <span class="jb-muted">Selected:</span>
                    <span class="fw-semibold text-truncate" style="max-width:10rem" data-ds-quote-name></span>
                    <button type="button" class="btn btn-link btn-sm p-0" data-ds-quote-preview>Preview</button>
                </div>
                <div class="jb-muted mt-1" style="font-size:var(--text-xs)">PDF or image, up to {{ \App\Services\LeadDisbursementService::MAX_QUOTATION_KB / 1024 }} MB</div>
            @elseif (! $model || ! $model->hasQuotation())
                <div class="jb-muted" style="font-size:var(--text-sm)">—</div>
            @endunless
            <x-input-error-bs :messages="$err('quotation')" />
        </div>
    </div>
</div>
