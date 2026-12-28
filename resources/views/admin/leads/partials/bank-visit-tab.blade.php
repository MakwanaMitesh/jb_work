{{--
    Bank Visit tab on the lead form: the Pre Sanction PDF (one per lead — a new upload replaces it)
    and any number of visit photos. Both have drag & drop and a preview; new files are saved with
    the lead form's Create / Update button (BankVisitFileService::saveFromRequest()). Saved files
    are previewed / downloaded / removed through the leads.bank-visit-files.* routes, which check
    the Bank Visit tab's permission. The preview modal and the [data-doc-preview] click handler
    live in _form.blade.php (shared with the Documents tab).
--}}
@php
    use App\Models\BankVisitFile;
    use App\Services\BankVisitFileService as BV;
    $bvFiles = $lead ? $lead->bankVisitFiles : collect();
    $bvPdf = $bvFiles->firstWhere('kind', BankVisitFile::KIND_PRE_SANCTION_PDF);
    $bvPhotos = $bvFiles->where('kind', BankVisitFile::KIND_PHOTO)->values();
    $bvReadonly = ($leadTabs['bank_visit'] ?? null) === 'view';
    $bvUrl = fn ($file, $inline = false) => route('admin.leads.bank-visit-files.download', array_filter([$lead, $file, 'inline' => $inline ? 1 : null]));
@endphp
<div id="bank-visit-panel" class="tab-panel jb-hidden" @if ($bvReadonly) data-readonly @endif>
    <div class="d-flex flex-column gap-4">
        <div class="border-bottom pb-3">
            <h3 class="jb-section-title mb-1">Bank Visit</h3>
            <p class="jb-muted m-0" style="font-size:var(--text-sm)">Upload the Pre Sanction PDF and photos taken at the bank visit. New files are saved when you save the lead.</p>
        </div>

        {{-- Pre Sanction PDF --}}
        <div>
            <div class="fw-semibold mb-2" style="font-size:var(--text-sm);color:var(--slate-800)">Pre Sanction PDF</div>

            @if ($bvPdf)
                <div class="bv-file-row mb-2">
                    <span class="bv-file-icon">PDF</span>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold text-truncate">{{ $bvPdf->original_name }}</div>
                        <div class="jb-muted" style="font-size:var(--text-xs)">{{ number_format($bvPdf->file_size / 1024, 1) }} KB · uploaded {{ $bvPdf->created_at?->format('d M Y, h:i A') }}</div>
                    </div>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-doc-preview
                        data-url="{{ $bvUrl($bvPdf, true) }}" data-download-url="{{ $bvUrl($bvPdf) }}"
                        data-mime="{{ $bvPdf->mime_type }}" data-name="{{ $bvPdf->original_name }}">Preview</button>
                    <a href="{{ $bvUrl($bvPdf) }}" class="btn btn-outline-secondary btn-sm">Download</a>
                    @unless ($bvReadonly)
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="deleteLeadDocument('{{ route('admin.leads.bank-visit-files.destroy', [$lead, $bvPdf]) }}')">Remove</button>
                    @endunless
                </div>
            @endif

            @unless ($bvReadonly)
                <label class="bv-dropzone" data-bv-drop="pdf">
                    <input type="file" name="bank_visit[pre_sanction_pdf]" accept="application/pdf,.pdf" class="jb-hidden" data-bv-input="pdf">
                    <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M12 18v-6M9 15l3-3 3 3"/></svg>
                    <div><span class="fw-semibold" style="color:var(--primary-600, #4f46e5)">Click to choose</span> or drag &amp; drop the PDF here</div>
                    <div class="jb-muted" style="font-size:var(--text-xs)">PDF only, up to {{ BV::MAX_PDF_KB / 1024 }} MB{{ $bvPdf ? ' — replaces the current file' : '' }}</div>
                </label>
                <div class="bv-file-row mt-2 jb-hidden" data-bv-pdf-selected>
                    <span class="bv-file-icon">PDF</span>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold text-truncate" data-bv-pdf-name></div>
                        <div class="jb-muted" style="font-size:var(--text-xs)">Selected — saved when you save the lead</div>
                    </div>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bv-pdf-preview>Preview</button>
                    <button type="button" class="btn btn-outline-danger btn-sm" data-bv-pdf-clear>Remove</button>
                </div>
                <div class="text-danger mt-1 jb-hidden" style="font-size:var(--text-xs)" data-bv-error="pdf"></div>
            @elseif (! $bvPdf)
                <div class="jb-muted" style="font-size:var(--text-sm)">No Pre Sanction PDF uploaded.</div>
            @endunless
            <x-input-error-bs :messages="$errors->get('bank_visit.pre_sanction_pdf')" />
        </div>

        {{-- Visit photos --}}
        <div>
            <div class="fw-semibold mb-2" style="font-size:var(--text-sm);color:var(--slate-800)">
                Bank Visit Photos
                @if ($bvPhotos->isNotEmpty())<span class="jb-muted fw-normal">({{ $bvPhotos->count() }} saved)</span>@endif
            </div>

            @if ($bvPhotos->isNotEmpty())
                <div class="bv-thumb-grid mb-3">
                    @foreach ($bvPhotos as $photo)
                        <div class="bv-thumb">
                            <button type="button" class="bv-thumb-img" data-doc-preview title="Preview {{ $photo->original_name }}"
                                data-url="{{ $bvUrl($photo, true) }}" data-download-url="{{ $bvUrl($photo) }}"
                                data-mime="{{ $photo->mime_type }}" data-name="{{ $photo->original_name }}">
                                <img src="{{ $bvUrl($photo, true) }}" alt="{{ $photo->original_name }}" loading="lazy">
                            </button>
                            <div class="bv-thumb-name" title="{{ $photo->original_name }}">{{ $photo->original_name }}</div>
                            <div class="d-flex justify-content-between align-items-center px-2 pb-2" style="font-size:var(--text-xs)">
                                <a href="{{ $bvUrl($photo) }}" class="text-decoration-none">Download</a>
                                @unless ($bvReadonly)
                                    <button type="button" class="btn btn-link btn-sm text-danger p-0" style="font-size:var(--text-xs)" onclick="deleteLeadDocument('{{ route('admin.leads.bank-visit-files.destroy', [$lead, $photo]) }}')">Remove</button>
                                @endunless
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @unless ($bvReadonly)
                <label class="bv-dropzone" data-bv-drop="photos">
                    <input type="file" name="bank_visit[photos][]" accept="image/jpeg,image/png,image/webp" multiple class="jb-hidden" data-bv-input="photos">
                    <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>
                    <div><span class="fw-semibold" style="color:var(--primary-600, #4f46e5)">Click to choose</span> or drag &amp; drop photos here</div>
                    <div class="jb-muted" style="font-size:var(--text-xs)">Multiple images allowed — JPG, PNG or WEBP, up to {{ BV::MAX_PHOTO_KB / 1024 }} MB each, {{ BV::MAX_PHOTOS_PER_SAVE }} per save</div>
                </label>
                <div class="text-danger mt-1 jb-hidden" style="font-size:var(--text-xs)" data-bv-error="photos"></div>
                <div class="bv-thumb-grid mt-3" data-bv-photo-list></div>
            @elseif ($bvPhotos->isEmpty())
                <div class="jb-muted" style="font-size:var(--text-sm)">No bank visit photos uploaded.</div>
            @endunless
            <x-input-error-bs :messages="$errors->get('bank_visit.photos')" />
            @foreach ($errors->get('bank_visit.photos.*') as $photoErrors)
                <x-input-error-bs :messages="$photoErrors" />
            @endforeach
        </div>
    </div>
</div>

<style>
    .bv-dropzone { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.35rem; padding:1.5rem 1rem; text-align:center; cursor:pointer;
        border:2px dashed var(--slate-300, #cbd5e1); border-radius:.75rem; background:var(--slate-50, #f8fafc); color:var(--slate-500, #64748b); font-size:var(--text-sm); transition:border-color .15s, background .15s; margin:0; }
    .bv-dropzone:hover, .bv-dropzone.is-dragover { border-color:var(--primary-500, #6366f1); background:var(--primary-50, #eef2ff); }
    .bv-file-row { display:flex; align-items:center; gap:.75rem; padding:.6rem .75rem; border:1px solid var(--slate-200, #e2e8f0); border-radius:.6rem; background:#fff; font-size:var(--text-sm); }
    .bv-file-icon { flex:none; display:inline-flex; align-items:center; justify-content:center; width:2.25rem; height:2.25rem; border-radius:.5rem; background:#fee2e2; color:#b91c1c; font-size:.65rem; font-weight:700; }
    .bv-thumb-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(140px, 1fr)); gap:.75rem; }
    .bv-thumb-grid:empty { display:none; }
    .bv-thumb { position:relative; border:1px solid var(--slate-200, #e2e8f0); border-radius:.6rem; overflow:hidden; background:#fff; }
    .bv-thumb-img { display:block; width:100%; aspect-ratio:4/3; padding:0; border:0; background:var(--slate-100, #f1f5f9); cursor:zoom-in; }
    .bv-thumb-img img { width:100%; height:100%; object-fit:cover; display:block; }
    .bv-thumb-name { padding:.35rem .5rem .15rem; font-size:var(--text-xs); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; color:var(--slate-700, #334155); }
    .bv-thumb-remove { position:absolute; top:.35rem; right:.35rem; width:1.6rem; height:1.6rem; border-radius:50%; border:0; background:rgba(15,23,42,.7); color:#fff; line-height:1; font-size:1rem; }
    .bv-thumb-badge { position:absolute; top:.35rem; left:.35rem; padding:.05rem .4rem; border-radius:.35rem; background:var(--primary-600, #4f46e5); color:#fff; font-size:.65rem; font-weight:600; }
</style>

<script>
(function () {
    const panel = document.getElementById('bank-visit-panel');
    if (!panel || panel.hasAttribute('data-readonly')) return;

    const MAX_PDF = {{ BV::MAX_PDF_KB }} * 1024;
    const MAX_PHOTO = {{ BV::MAX_PHOTO_KB }} * 1024;
    const MAX_PHOTOS = {{ BV::MAX_PHOTOS_PER_SAVE }};
    const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    const pdfInput = panel.querySelector('[data-bv-input="pdf"]');
    const photoInput = panel.querySelector('[data-bv-input="photos"]');
    const photoList = panel.querySelector('[data-bv-photo-list]');
    let photos = new DataTransfer();   // the files photoInput will submit
    let pdfUrl = null;

    const showError = (kind, msg) => {
        const el = panel.querySelector(`[data-bv-error="${kind}"]`);
        if (!el) return;
        el.textContent = msg || '';
        el.classList.toggle('jb-hidden', !msg);
    };

    // Drag & drop on both zones.
    panel.querySelectorAll('[data-bv-drop]').forEach(zone => {
        ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, e => { e.preventDefault(); zone.classList.add('is-dragover'); }));
        ['dragleave', 'dragend', 'drop'].forEach(ev => zone.addEventListener(ev, e => { e.preventDefault(); zone.classList.remove('is-dragover'); }));
        zone.addEventListener('drop', e => {
            const files = Array.from(e.dataTransfer?.files || []);
            if (zone.dataset.bvDrop === 'pdf') setPdf(files[0]); else addPhotos(files);
        });
    });

    // ---- Pre Sanction PDF ----
    const pdfRow = panel.querySelector('[data-bv-pdf-selected]');
    function setPdf(file) {
        showError('pdf', '');
        if (!file) return;
        const isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
        if (!isPdf) { showError('pdf', `"${file.name}" is not a PDF.`); clearPdf(); return; }
        if (file.size > MAX_PDF) { showError('pdf', `"${file.name}" is larger than ${MAX_PDF / 1048576} MB.`); clearPdf(); return; }
        const dt = new DataTransfer();
        dt.items.add(file);
        pdfInput.files = dt.files;
        if (pdfUrl) URL.revokeObjectURL(pdfUrl);
        pdfUrl = URL.createObjectURL(file);
        pdfRow.querySelector('[data-bv-pdf-name]').textContent = file.name;
        pdfRow.classList.remove('jb-hidden');
    }
    function clearPdf() {
        pdfInput.value = '';
        if (pdfUrl) { URL.revokeObjectURL(pdfUrl); pdfUrl = null; }
        pdfRow.classList.add('jb-hidden');
    }
    pdfInput.addEventListener('change', () => setPdf(pdfInput.files[0]));
    pdfRow.querySelector('[data-bv-pdf-clear]').addEventListener('click', clearPdf);
    pdfRow.querySelector('[data-bv-pdf-preview]').addEventListener('click', () => {
        const file = pdfInput.files[0];
        if (file && pdfUrl) openDocPreview({ url: pdfUrl, mime: 'application/pdf', name: file.name });
    });

    // ---- Photos ----
    // The input's own selection is merged into `photos`, so choosing again adds instead of replacing.
    photoInput.addEventListener('change', () => {
        const picked = Array.from(photoInput.files);
        photoInput.files = photos.files;   // restore the accumulated list first
        addPhotos(picked);
    });

    function addPhotos(files) {
        const rejected = [];
        files.forEach(file => {
            if (!PHOTO_TYPES.includes(file.type)) { rejected.push(`"${file.name}" is not a JPG, PNG or WEBP image`); return; }
            if (file.size > MAX_PHOTO) { rejected.push(`"${file.name}" is larger than ${MAX_PHOTO / 1048576} MB`); return; }
            if (photos.files.length >= MAX_PHOTOS) { rejected.push(`"${file.name}" skipped — at most ${MAX_PHOTOS} photos per save`); return; }
            const dup = Array.from(photos.files).some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
            if (!dup) photos.items.add(file);
        });
        showError('photos', rejected.join('. '));
        syncPhotos();
    }

    function removePhoto(index) {
        const next = new DataTransfer();
        Array.from(photos.files).forEach((f, i) => { if (i !== index) next.items.add(f); });
        photos = next;
        syncPhotos();
    }

    function syncPhotos() {
        photoInput.files = photos.files;
        photoList.querySelectorAll('img').forEach(img => URL.revokeObjectURL(img.src));
        photoList.innerHTML = '';
        Array.from(photos.files).forEach((file, i) => {
            const url = URL.createObjectURL(file);
            const card = document.createElement('div');
            card.className = 'bv-thumb';

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'bv-thumb-img';
            btn.title = 'Preview ' + file.name;
            const img = document.createElement('img');
            img.src = url;
            img.alt = file.name;
            btn.appendChild(img);
            btn.addEventListener('click', () => openDocPreview({ url, mime: file.type, name: file.name }));

            const badge = document.createElement('span');
            badge.className = 'bv-thumb-badge';
            badge.textContent = 'New';

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'bv-thumb-remove';
            remove.title = 'Remove';
            remove.setAttribute('aria-label', 'Remove ' + file.name);
            remove.textContent = '×';
            remove.addEventListener('click', () => removePhoto(i));

            const name = document.createElement('div');
            name.className = 'bv-thumb-name pb-2';
            name.title = file.name;
            name.textContent = file.name;

            card.append(btn, badge, remove, name);
            photoList.appendChild(card);
        });
    }
})();
</script>
