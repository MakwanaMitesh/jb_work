{{-- One tickable Lead tab on the Role form. Expects $tabKey, $label, $owner (other role's name or null), $checked, $placeholder. --}}
<label class="jb-perm-chip" @if ($owner) title="Already assigned to the {{ $owner }} role" style="opacity:.5;cursor:not-allowed" @endif>
    <input type="checkbox" class="form-check-input m-0" name="lead_tabs[]" value="{{ $tabKey }}"
        @checked($checked) @disabled($owner)>
    <span>{{ $label }}</span>
    @if ($placeholder)<span class="jb-badge jb-badge-xs jb-badge-amber">New</span>@endif
    @if ($owner)<span class="jb-muted" style="font-size:var(--text-xs)">({{ $owner }})</span>@endif
</label>
