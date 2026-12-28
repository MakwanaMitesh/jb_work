<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadTabFile;
use App\Models\User;
use App\Support\LeadModuleAccess;
use App\Support\LeadTabFileSlots as Slots;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Uploads into lead tabs' file slots, sent with the lead form's Create / Update button as
 * tab_files[<tab>][<slot>][] — see LeadTabFileSlots for which tabs and slots exist.
 */
class LeadTabFileService
{
    public const FIELD = 'tab_files';

    public static function rules(): array
    {
        $f = self::FIELD;

        $rules = [
            $f => ['nullable', 'array'],
            "{$f}.*" => ['nullable', 'array'],
            "{$f}.*.*" => ['nullable', 'array', 'max:'.Slots::MAX_FILES_PER_SAVE],
            // Files in unknown slots are ignored by saveFromRequest(); this only bounds them.
            "{$f}.*.*.*" => ['file', 'max:'.Slots::DEFAULT_MAX_KB],
        ];

        // Each known slot's own file types (photo-only slots accept images only).
        foreach (Slots::SLOTS as $tab => $slots) {
            foreach (array_keys($slots) as $slot) {
                $rules["{$f}.{$tab}.{$slot}.*"] = ['file', 'mimes:'.implode(',', Slots::mimes($tab, $slot)), 'max:'.Slots::DEFAULT_MAX_KB];
            }
        }

        return $rules;
    }

    public static function messages(): array
    {
        $f = self::FIELD;

        // Slot-specific messages first: Laravel uses the first wildcard key that matches.
        $messages = [];
        foreach (Slots::SLOTS as $tab => $slots) {
            foreach ($slots as $slot => $def) {
                if (Slots::pdfOnly($tab, $slot)) {
                    $messages["{$f}.{$tab}.{$slot}.*.mimes"] = "The {$def['label']} must be a PDF file.";
                } elseif (Slots::imagesOnly($tab, $slot)) {
                    $messages["{$f}.{$tab}.{$slot}.*.mimes"] = "The {$def['label']} must be an image (".strtoupper(implode(', ', array_diff(Slots::mimes($tab, $slot), ['jpeg']))).').';
                }
            }
        }

        return $messages + [
            "{$f}.*.*.max" => 'You can upload at most '.Slots::MAX_FILES_PER_SAVE.' files at a time.',
            "{$f}.*.*.*.mimes" => 'Each file must be a PDF or an image (JPG, PNG, WEBP).',
            "{$f}.*.*.*.max" => 'Each file may not be larger than '.(Slots::DEFAULT_MAX_KB / 1024).' MB.',
        ];
    }

    public function saveFromRequest(Request $request, Lead $lead, User $user): void
    {
        foreach (Slots::SLOTS as $tab => $slots) {
            $uploads = [];
            foreach ($slots as $slot => $def) {
                $files = array_values(array_filter((array) $request->file(self::FIELD.".{$tab}.{$slot}", [])));
                if ($files) {
                    $uploads[$slot] = $def['multiple'] ? $files : [end($files)];
                }
            }
            if (! $uploads) {
                continue;
            }

            if (! LeadModuleAccess::isModuleEditable($user, $lead, $tab)) {
                abort(403, 'You cannot upload files to the '.\App\Support\LeadTabs::label($tab).' tab of this lead — it is not assigned to you.');
            }

            foreach ($uploads as $slot => $files) {
                if (! $slots[$slot]['multiple']) {
                    $lead->tabFiles()->where('tab', $tab)->where('slot', $slot)->get()->each(fn ($old) => $this->delete($old));
                }
                foreach ($files as $file) {
                    $this->store($lead, $user, $tab, $slot, $file);
                }
                $count = count($files);
                $lead->logActivity($user->id, 'document_uploaded',
                    \App\Support\LeadTabs::label($tab).': '.Slots::label($tab, $slot).($count > 1 ? " ({$count} files)" : " '{$files[0]->getClientOriginalName()}'").' uploaded');
            }
        }
    }

    public function delete(LeadTabFile $file): void
    {
        Storage::disk('public')->delete($file->file_path);
        $file->delete();
    }

    private function store(Lead $lead, User $user, string $tab, string $slot, UploadedFile $file): LeadTabFile
    {
        return LeadTabFile::create([
            'lead_id' => $lead->id,
            'tab' => $tab,
            'slot' => $slot,
            'file_path' => $file->store("leads/{$lead->id}/".str_replace('_', '-', $tab), 'public'),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'file_size' => $file->getSize() ?: 0,
            'uploaded_by' => $user->id,
        ]);
    }
}
