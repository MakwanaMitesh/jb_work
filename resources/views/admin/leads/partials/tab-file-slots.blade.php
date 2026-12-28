{{--
    Panel for a lead tab whose content is file uploads (LeadTabFileSlots::SLOTS[$tabKey]).
    Expects $tabKey, $lead and optionally $intro. Each slot has a drag & drop zone, a preview of
    picked files before saving, and its saved files with Preview / Download / Remove. New files are
    saved with the lead form's Create / Update button (LeadTabFileService::saveFromRequest()).
    Preview uses the shared [data-doc-preview] modal in _form.blade.php.
--}}
@php
    use App\Support\LeadTabFileSlots as Slots;
    $LT = \App\Support\LeadTabs::class;
    $tfDom = $LT::dom($tabKey);
    $tfReadonly = ($leadTabs[$tabKey] ?? null) === 'view';
    $tfSaved = $lead ? $lead->tabFiles->where('tab', $tabKey)->groupBy('slot') : collect();
    $tfUrl = fn ($file, $inline = false) => route('admin.leads.tab-files.download', array_filter([$lead, $file, 'inline' => $inline ? 1 : null]));
@endphp
<div id="{{ $tfDom }}-panel" class="tab-panel jb-hidden" @if ($tfReadonly) data-readonly @endif>
    <div class="d-flex flex-column gap-4">
        <div class="border-bottom pb-3">
            <h3 class="jb-section-title mb-1">{{ $LT::label($tabKey) }}</h3>
            <p class="jb-muted m-0" style="font-size:var(--text-sm)">{{ $intro ?? 'Upload the files for this section.' }} New files are saved when you save the lead.</p>
        </div>

        <div class="row g-3">
            @foreach (Slots::slotsFor($tabKey) as $slot => $def)
                @php
                    $files = $tfSaved->get($slot, collect());
                    $slotMimes = Slots::mimes($tabKey, $slot);
                    $imagesOnly = Slots::imagesOnly($tabKey, $slot);
                    $typesText = match (true) {
                        $imagesOnly => 'Image ('.strtoupper(implode(', ', array_diff($slotMimes, ['jpeg']))).')',
                        Slots::pdfOnly($tabKey, $slot) => 'PDF only',
                        default => 'PDF or image',
                    };
                @endphp
                <div class="col-12 col-lg-6">
                    <div class="tf-slot h-100 {{ $imagesOnly ? 'tf-slot-photo' : '' }}" data-tf-slot data-multiple="{{ $def['multiple'] ? '1' : '0' }}" data-ext='@json(array_values($slotMimes))' data-types-text="{{ $typesText }}">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <div class="fw-semibold" style="font-size:var(--text-sm);color:var(--slate-800)">{{ $def['label'] }}@if (Slots::isRequired($tabKey, $slot))<span class="text-danger"> *</span>@endif</div>
                                <div class="jb-muted" style="font-size:var(--text-xs)">
                                    {{ $def['hint'] ?? ($def['multiple'] ? 'Multiple files allowed' : 'One file — a new upload replaces it') }}
                                </div>
                            </div>
                            @if ($files->isNotEmpty())
                                <span class="jb-badge jb-badge-green">Uploaded{{ $files->count() > 1 ? ' · '.$files->count() : '' }}</span>
                            @else
                                <span class="jb-badge jb-badge-slate">Pending</span>
                            @endif
                        </div>

                        @foreach ($files as $file)
                            <div class="tf-file">
                                @if ($file->isImage())
                                    <img src="{{ $tfUrl($file, true) }}" alt="{{ $file->original_name }}" class="tf-file-thumb" loading="lazy" data-doc-preview
                                        data-url="{{ $tfUrl($file, true) }}" data-download-url="{{ $tfUrl($file) }}"
                                        data-mime="{{ $file->mime_type }}" data-name="{{ $file->original_name }}" title="Preview">
                                @else
                                    <span class="tf-file-icon">{{ strtoupper(pathinfo($file->original_name, PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                                @endif
                                <div class="flex-grow-1" style="min-width:0">
                                    <div class="fw-semibold text-truncate" title="{{ $file->original_name }}">{{ $file->original_name }}</div>
                                    <div class="jb-muted" style="font-size:var(--text-xs)">{{ number_format($file->file_size / 1024, 1) }} KB · {{ $file->created_at?->format('d M Y') }}</div>
                                </div>
                                <button type="button" class="btn btn-outline-primary btn-sm" data-doc-preview
                                    data-url="{{ $tfUrl($file, true) }}" data-download-url="{{ $tfUrl($file) }}"
                                    data-mime="{{ $file->mime_type }}" data-name="{{ $file->original_name }}">Preview</button>
                                <a href="{{ $tfUrl($file) }}" class="btn btn-outline-secondary btn-sm" title="Download">⭳</a>
                                @unless ($tfReadonly)
                                    <button type="button" class="btn btn-outline-danger btn-sm" title="Remove" onclick="deleteLeadDocument('{{ route('admin.leads.tab-files.destroy', [$lead, $file]) }}')">✕</button>
                                @endunless
                            </div>
                        @endforeach

                        @unless ($tfReadonly)
                            <label class="tf-dropzone" data-tf-drop>
                                <input type="file" name="tab_files[{{ $tabKey }}][{{ $slot }}][]" accept="{{ $imagesOnly ? implode(',', array_map(fn ($e) => 'image/'.($e === 'jpg' ? 'jpeg' : $e), array_unique(array_diff($slotMimes, ['jpeg'])))) . ',' : '' }}{{ implode(',', array_map(fn ($e) => '.'.$e, $slotMimes)) }}" class="jb-hidden" @if ($def['multiple']) multiple @endif>
                                <svg width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v12"/></svg>
                                <div><span class="fw-semibold" style="color:var(--primary-600, #4f46e5)">Click to choose</span> or drag &amp; drop {{ $def['multiple'] ? 'files' : 'a file' }}</div>
                                <div class="jb-muted" style="font-size:var(--text-xs)">{{ $typesText }}, up to {{ Slots::DEFAULT_MAX_KB / 1024 }} MB{{ ! $def['multiple'] && $files->isNotEmpty() ? ' — replaces the current file' : '' }}</div>
                            </label>
                            <div class="text-danger mt-1 jb-hidden" style="font-size:var(--text-xs)" data-tf-error></div>
                            <div class="d-flex flex-column gap-2 mt-2" data-tf-picked></div>
                        @elseif ($files->isEmpty())
                            <div class="jb-muted" style="font-size:var(--text-sm)">Not uploaded.</div>
                        @endunless

                        <x-input-error-bs :messages="$errors->get('tab_files.'.$tabKey.'.'.$slot)" />
                        @foreach ($errors->get('tab_files.'.$tabKey.'.'.$slot.'.*') as $fileErrors)
                            <x-input-error-bs :messages="$fileErrors" />
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

@once
<style>
    .tf-slot { border:1px solid var(--slate-200, #e2e8f0); border-radius:.75rem; background:#fff; padding:1rem; display:flex; flex-direction:column; gap:.5rem; }
    .tf-dropzone { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:.25rem; padding:1rem; margin:0; text-align:center; cursor:pointer;
        border:2px dashed var(--slate-300, #cbd5e1); border-radius:.6rem; background:var(--slate-50, #f8fafc); color:var(--slate-500, #64748b); font-size:var(--text-sm); transition:border-color .15s, background .15s; }
    .tf-dropzone:hover, .tf-dropzone.is-dragover { border-color:var(--primary-500, #6366f1); background:var(--primary-50, #eef2ff); }
    .tf-file { display:flex; align-items:center; gap:.6rem; padding:.45rem .6rem; border:1px solid var(--slate-200, #e2e8f0); border-radius:.5rem; font-size:var(--text-sm); }
    .tf-file.is-new { border-style:dashed; background:var(--primary-50, #eef2ff); }
    .tf-file-thumb { flex:none; width:2.5rem; height:2.5rem; object-fit:cover; border-radius:.35rem; background:var(--slate-100, #f1f5f9); }
    .tf-slot-photo .tf-file-thumb { width:6rem; height:4.5rem; cursor:zoom-in; }
    .tf-file-icon { flex:none; display:inline-flex; align-items:center; justify-content:center; width:2.5rem; height:2.5rem; border-radius:.35rem; background:#fee2e2; color:#b91c1c; font-size:.6rem; font-weight:700; }
</style>

<script>
// Drag & drop + "picked but not saved" previews for every [data-tf-slot] on the page. Multiple
// slots accumulate picks across choices / drops; single slots keep only the latest file.
document.addEventListener('DOMContentLoaded', () => {
    const MAX_BYTES = {{ Slots::DEFAULT_MAX_KB }} * 1024;
    const MAX_FILES = {{ Slots::MAX_FILES_PER_SAVE }};

    document.querySelectorAll('[data-tf-slot]').forEach(slot => {
        const input = slot.querySelector('[data-tf-drop] input[type="file"]');
        if (!input || slot.closest('[data-readonly]')) return;
        const zone = slot.querySelector('[data-tf-drop]');
        const pickedList = slot.querySelector('[data-tf-picked]');
        const errorEl = slot.querySelector('[data-tf-error]');
        const multiple = slot.dataset.multiple === '1';
        const OK_EXT = JSON.parse(slot.dataset.ext || '[]');
        const typesText = slot.dataset.typesText || 'PDF or image';
        let picked = new DataTransfer();
        let urls = [];

        const showError = msg => { errorEl.textContent = msg || ''; errorEl.classList.toggle('jb-hidden', !msg); };

        function add(files) {
            const rejected = [];
            if (!multiple) picked = new DataTransfer();
            for (const file of files) {
                const ext = (file.name.split('.').pop() || '').toLowerCase();
                if (!OK_EXT.includes(ext)) { rejected.push(`"${file.name}" is not allowed — ${typesText} only`); continue; }
                if (file.size > MAX_BYTES) { rejected.push(`"${file.name}" is larger than ${MAX_BYTES / 1048576} MB`); continue; }
                if (picked.files.length >= MAX_FILES) { rejected.push(`"${file.name}" skipped — at most ${MAX_FILES} files per save`); continue; }
                const dup = Array.from(picked.files).some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
                if (!dup) picked.items.add(file);
                if (!multiple) break;
            }
            showError(rejected.join('. '));
            sync();
        }

        function removeAt(index) {
            const next = new DataTransfer();
            Array.from(picked.files).forEach((f, i) => { if (i !== index) next.items.add(f); });
            picked = next;
            sync();
        }

        function sync() {
            input.files = picked.files;
            urls.forEach(u => URL.revokeObjectURL(u));
            urls = [];
            pickedList.innerHTML = '';
            Array.from(picked.files).forEach((file, i) => {
                const url = URL.createObjectURL(file);
                urls.push(url);
                const row = document.createElement('div');
                row.className = 'tf-file is-new';

                let thumb;
                if (file.type.startsWith('image/')) {
                    thumb = document.createElement('img');
                    thumb.src = url;
                    thumb.alt = '';
                    thumb.className = 'tf-file-thumb';
                    thumb.title = 'Preview';
                    thumb.addEventListener('click', () => openDocPreview({ url, mime: file.type, name: file.name }));
                } else {
                    thumb = document.createElement('span');
                    thumb.className = 'tf-file-icon';
                    thumb.textContent = (file.name.split('.').pop() || 'FILE').toUpperCase();
                }

                const info = document.createElement('div');
                info.className = 'flex-grow-1';
                info.style.minWidth = '0';
                const name = document.createElement('div');
                name.className = 'fw-semibold text-truncate';
                name.title = file.name;
                name.textContent = file.name;
                const meta = document.createElement('div');
                meta.className = 'jb-muted';
                meta.style.fontSize = 'var(--text-xs)';
                meta.textContent = `${(file.size / 1024).toFixed(1)} KB · new — saved with the lead`;
                info.append(name, meta);

                const preview = document.createElement('button');
                preview.type = 'button';
                preview.className = 'btn btn-outline-primary btn-sm';
                preview.textContent = 'Preview';
                preview.addEventListener('click', () => openDocPreview({ url, mime: file.type, name: file.name }));

                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'btn btn-outline-danger btn-sm';
                remove.title = 'Remove';
                remove.textContent = '✕';
                remove.addEventListener('click', () => removeAt(i));

                row.append(thumb, info, preview, remove);
                pickedList.appendChild(row);
            });
        }

        input.addEventListener('change', () => {
            const chosen = Array.from(input.files);
            input.files = picked.files;   // keep earlier picks; add() merges the new ones
            add(chosen);
        });
        ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, e => { e.preventDefault(); zone.classList.add('is-dragover'); }));
        ['dragleave', 'dragend', 'drop'].forEach(ev => zone.addEventListener(ev, e => { e.preventDefault(); zone.classList.remove('is-dragover'); }));
        zone.addEventListener('drop', e => add(Array.from(e.dataTransfer?.files || [])));
    });
});
</script>
@endonce
