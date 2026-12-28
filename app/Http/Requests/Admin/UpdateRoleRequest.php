<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('role'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($this->route('role'))],
            'description' => ['nullable', 'string', 'max:255'],
            'sla_days' => ['nullable', 'integer', 'min:1'],
            'lead_step' => ['nullable', 'integer', 'min:1', 'max:99'],
            'allow_send_back' => ['nullable', 'boolean'],
            'lead_tabs' => ['nullable', 'array'],
            'lead_tabs.*' => ['string', \Illuminate\Validation\Rule::in(\App\Support\LeadTabs::keys())],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ];
    }

    /**
     * A lead tab belongs to one role only — otherwise it would be unclear whose employee fills it in.
     */
    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator) {
                $current = $this->route('role');
                $others = \App\Models\Role::query()
                    ->whereNotNull('lead_tabs')
                    ->when($current instanceof \App\Models\Role, fn ($q) => $q->whereKeyNot($current->id))
                    ->get(['name', 'lead_tabs']);

                // Two roles on the same step would make the order ambiguous.
                $step = $this->input('lead_step');
                if ($step !== null && $step !== '' && $this->input('lead_tabs')) {
                    $clash = \App\Models\Role::query()
                        ->whereNotNull('lead_tabs')
                        ->where('lead_step', (int) $step)
                        ->when($current instanceof \App\Models\Role, fn ($q) => $q->whereKeyNot($current->id))
                        ->value('name');
                    if ($clash) {
                        $validator->errors()->add('lead_step', "Step {$step} is already used by the {$clash} role.");
                    }
                }

                foreach ((array) $this->input('lead_tabs', []) as $key) {
                    $owner = $others->first(fn ($r) => in_array($key, $r->lead_tabs ?? [], true));
                    if ($owner) {
                        $validator->errors()->add('lead_tabs', \App\Support\LeadTabs::label($key) . " is already assigned to the {$owner->name} role.");
                    }
                }
            },
        ];
    }
}
