<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLeadRequest extends FormRequest
{
    /**
     * Document Master's "Required" documents are not demanded on every save — a lead is filled in
     * tab by tab (Save & Next). They are enforced when the lead is transferred to the next role
     * (LeadWorkflow::tabProgress(), Documents tab).
     */
    private const REQUIRE_DOCUMENTS_ON_SAVE = false;

    public function authorize(): bool
    {
        return $this->user()->can('leads.edit');
    }

    /**
     * A user who can't edit the Details Sheet on this lead never receives its fields (the tab is
     * hidden or read-only, and read-only inputs aren't submitted), yet name / mobile / loan product /
     * status are required here. Backfill them from the lead so validation passes; the controller
     * strips them again (LeadModuleAccess::filterFieldsForUser()), so nothing is overwritten.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(\App\Support\LeadFieldRules::normalize($this->all())); // "1,00,000" → 100000, PAN/GST/IFSC upper-case

        $lead = $this->route('lead');
        if (! $lead instanceof \App\Models\Lead) {
            return;
        }

        if (\App\Support\LeadModuleAccess::tabAllows($this->user(), $lead, 'details_sheet', true)) {
            return;
        }

        $this->merge(collect(['name', 'mobile_number', 'loan_product_id', 'status'])
            ->mapWithKeys(fn ($field) => [$field => $lead->{$field}])
            ->all());
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(\App\Support\ApplicationFormData::rules(), \App\Support\StockStatementData::rules(), \App\Support\OpinionReportData::rules(), \App\Support\CmaProfileData::rules(), \App\Support\DprData::rules(), \App\Services\LeadQueryService::leadFormRules(), \App\Services\BankVisitFileService::rules(), \App\Services\LeadDisbursementService::rules(), \App\Services\LeadTabFileService::rules(), [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile_number' => ['required', 'string', 'regex:/^\+?[1-9]\d{1,14}$/'],
            'alternate_mobile_number' => ['nullable', 'string', 'regex:/^\+?[1-9]\d{1,14}$/'],
            'agent_id' => ['nullable', 'exists:agents,id'],
            'bank_id' => ['nullable', 'exists:banks,id'],
            'loan_product_id' => ['required', 'exists:loan_products,id'],
            'constitution_id' => ['nullable', 'exists:customer_constitutions,id'],
            'city_id' => ['nullable', 'exists:cities,id'],
            'source' => ['nullable', 'string', 'max:100'],
            'status' => ['required', 'string', 'in:new,contacted,in_progress,converted,lost,visit_pending,visit_completed,documentation_pending,documentation_in_progress,documentation_completed,under_process,approved,rejected,completed,cancelled'],
            'notes' => ['nullable', 'string', 'max:1000'],
            
            // New KYC Fields
            'date_of_birth' => ['nullable', 'date'],
            'place_of_birth' => ['nullable', 'string', 'max:150'],
            'occupation' => ['nullable', 'string', 'max:150'],
            'gender' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string'],
            'aadhar_card' => ['nullable', 'string', 'max:30'],
            'pan_card' => ['nullable', 'string', 'max:30'],
            'udyam_registration' => ['nullable', 'string', 'max:50'],
            'fssai_license' => ['nullable', 'string', 'max:100'],
            'education' => ['nullable', 'string', 'max:100'],
            'mother_name' => ['nullable', 'string', 'max:150'],
            'father_full_name' => ['nullable', 'string', 'max:150'],
            'relationship' => ['nullable', 'string', 'in:Son,Daughter,Wife'],

            // ITR
            'itr_id' => ['nullable', 'string', 'max:100'],
            'itr_password' => ['nullable', 'string', 'max:100'],
            'itr_audited' => ['nullable', 'string', 'max:10'],
            'itr_ay_2026_27' => ['nullable', 'boolean'],
            'itr_ay_2025_26' => ['nullable', 'boolean'],
            'itr_ay_2024_25' => ['nullable', 'boolean'],
            'itr_details' => ['nullable', 'array'],
            'itr_details.*.assessment_year' => ['nullable', 'string', 'max:100'],
            'itr_details.*.itr_audited' => ['nullable', 'string', 'max:10'],
            'itr_details.*.audit_report' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'itr_details.*.itr_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'itr_details.*.computation' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'itr_details.*.itr_form' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            
            // Bank Details (JSON Array)
            'bank_details' => ['nullable', 'array'],
            'bank_details.*.bank_name' => ['nullable', 'string', 'max:150'],
            'bank_details.*.account_number' => ['nullable', 'string', 'max:50'],
            'bank_details.*.account_type' => ['nullable', 'string', 'max:50'],
            'bank_details.*.ifsc_code' => ['nullable', 'string', 'max:30'],
            
            // Bank Loan Verification Details
            'bank_loan_details' => ['nullable', 'array'],
            
            // Business Details
            'business_name' => ['nullable', 'string', 'max:150'],
            'constitution_of_business' => ['nullable', 'string', 'max:100'],
            'introduction' => ['nullable', 'string'],
            'business_address' => ['nullable', 'string'],
            'gst_applicable' => ['nullable', 'string', 'max:10'],
            'gst_number' => ['nullable', 'string', 'max:50'],
            'gst_id' => ['nullable', 'string', 'max:100'],
            'gst_password' => ['nullable', 'string', 'max:100'],
            'firm_name' => ['nullable', 'string', 'max:150'],
            'business_activity' => ['nullable', 'string', 'max:50'],
            'business_experience' => ['nullable', 'string', 'max:100'],
            'no_of_manpower' => ['nullable', 'string', 'max:50'],
            'business_location' => ['nullable', 'string', 'max:150'],
            'area_of_premises' => ['nullable', 'string', 'max:100'],
            'land_and_factory_building' => ['nullable', 'string'],
            'connectivity' => ['nullable', 'string', 'max:150'],
            
            // Required Loan
            'required_loan_amount' => ['nullable', 'string', 'max:50'],
            'cc_amount' => ['nullable', 'string', 'max:50'],
            'cc_details' => ['nullable', 'string'],
            'term_loan_amount' => ['nullable', 'string', 'max:50'],
            'term_loan_machinery_details' => ['nullable', 'string'],
            
            // Current Loans (JSON Array)
            'current_loans' => ['nullable', 'array'],
            'current_loans.*.bank_name' => ['nullable', 'string', 'max:150'],
            'current_loans.*.loan_type' => ['nullable', 'string', 'max:100'],
            'current_loans.*.loan_amount' => ['nullable', 'string', 'max:50'],
            'current_loans.*.disburse_date' => ['nullable', 'string', 'max:50'],
            'current_loans.*.emi' => ['nullable', 'string', 'max:50'],
            'current_loans.*.outstanding_amount' => ['nullable', 'string', 'max:50'],
            'current_loans.*.tenure' => ['nullable', 'string', 'max:50'],
        ], \App\Support\LeadFieldRules::rules($this->route('lead'))); // Aadhaar / PAN / GST / IFSC formats, numeric amounts
    }

    public function messages(): array
    {
        return \App\Services\LeadQueryService::leadFormMessages() + \App\Services\BankVisitFileService::messages() + \App\Services\LeadDisbursementService::messages() + \App\Services\LeadTabFileService::messages() + [
            'mobile_number.regex' => 'The mobile number must be a valid phone number (e.g. +919876543210).',
            'alternate_mobile_number.regex' => 'The alternate mobile number must be a valid phone number (e.g. +919876543210).',
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            // One lead in progress per mobile number.
            if (! $validator->errors()->has('mobile_number') && ($other = \App\Support\LeadFieldRules::duplicateOf($this->input('mobile_number'), $this->route('lead')))) {
                $validator->errors()->add('mobile_number', \App\Support\LeadFieldRules::duplicateMessage($other));
            }

            // "Completed" is set by the workflow when the last role finishes, not by hand.
            if ($statusError = app(\App\Services\LeadWorkflow::class)->statusError($this->route('lead'), $this->input('status'))) {
                $validator->errors()->add('status', $statusError);
            }

            $productId = $this->input('loan_product_id');
            $constitutionId = $this->input('constitution_id');
            
            if ($productId) {
                $product = \App\Models\LoanProduct::find($productId);
                if (!$product || $product->status !== 'active') {
                    $validator->errors()->add('loan_product_id', 'The selected loan product is inactive or invalid.');
                }
            }

            if ($constitutionId) {
                $constitution = \App\Models\CustomerConstitution::find($constitutionId);
                if (!$constitution || $constitution->status !== 'active') {
                    $validator->errors()->add('constitution_id', 'The selected customer constitution is inactive or invalid.');
                }
            }

            $this->validateLeadDocuments($validator);
        });
    }

    protected function validateLeadDocuments($validator)
    {
        $lead = $this->route('lead');
        $documentTypes = \App\Models\DocumentType::where('status', 'active')->get();

        foreach ($documentTypes as $docType) {
            $code = $docType->code;
            $id = $docType->id;
            $allowedMimes = implode(',', $docType->allowed_file_types ?? ['pdf', 'jpg', 'jpeg', 'png']);
            $maxSizeKb = $docType->max_file_size_kb;

            if ($docType->has_front_back) {
                $frontFile = $this->file("documents.{$code}.front") ?? $this->file("documents.{$id}.front");
                $backFile = $this->file("documents.{$code}.back") ?? $this->file("documents.{$id}.back");

                $hasExistingFront = $lead && $lead->leadDocuments()->where('document_type_id', $docType->id)->where('side', 'front')->exists();
                $hasExistingBack = $lead && $lead->leadDocuments()->where('document_type_id', $docType->id)->where('side', 'back')->exists();

                if (self::REQUIRE_DOCUMENTS_ON_SAVE && $docType->is_required) {
                    if (!$frontFile && !$hasExistingFront) {
                        $validator->errors()->add("documents.{$code}.front", "The {$docType->name} (Front side) is required.");
                    }
                    if (!$backFile && !$hasExistingBack) {
                        $validator->errors()->add("documents.{$code}.back", "The {$docType->name} (Back side) is required.");
                    }
                }

                if ($frontFile) {
                    $this->validateUploadedFile($validator, "documents.{$code}.front", $frontFile, $allowedMimes, $maxSizeKb, "{$docType->name} (Front side)");
                }
                if ($backFile) {
                    $this->validateUploadedFile($validator, "documents.{$code}.back", $backFile, $allowedMimes, $maxSizeKb, "{$docType->name} (Back side)");
                }
            } elseif ($docType->allow_multiple) {
                $files = $this->file("documents.{$code}.files") ?? $this->file("documents.{$id}.files") ?? $this->file("documents.{$code}") ?? [];
                if (!is_array($files) && $files) {
                    $files = [$files];
                }

                $hasExisting = $lead && $lead->leadDocuments()->where('document_type_id', $docType->id)->exists();

                if (self::REQUIRE_DOCUMENTS_ON_SAVE && $docType->is_required && empty($files) && !$hasExisting) {
                    $validator->errors()->add("documents.{$code}", "At least one {$docType->name} document is required.");
                }

                foreach ($files as $idx => $f) {
                    if ($f) {
                        $this->validateUploadedFile($validator, "documents.{$code}.{$idx}", $f, $allowedMimes, $maxSizeKb, "{$docType->name} file #" . ($idx + 1));
                    }
                }
            } else {
                $singleFile = $this->file("documents.{$code}.file") ?? $this->file("documents.{$id}.file") ?? $this->file("documents.{$code}") ?? $this->file("documents.{$id}");
                $hasExisting = $lead && $lead->leadDocuments()->where('document_type_id', $docType->id)->exists();

                if (self::REQUIRE_DOCUMENTS_ON_SAVE && $docType->is_required && !$singleFile && !$hasExisting) {
                    $validator->errors()->add("documents.{$code}", "The {$docType->name} document is required.");
                }

                if ($singleFile) {
                    $this->validateUploadedFile($validator, "documents.{$code}", $singleFile, $allowedMimes, $maxSizeKb, $docType->name);
                }
            }
        }
    }

    protected function validateUploadedFile($validator, $key, $file, $allowedMimes, $maxSizeKb, $label)
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $allowedArray = array_map('trim', explode(',', $allowedMimes));

        if (!in_array($ext, $allowedArray)) {
            $validator->errors()->add($key, "The {$label} must be a file of type: " . implode(', ', $allowedArray) . ".");
        }

        if (($file->getSize() / 1024) > $maxSizeKb) {
            $maxMb = round($maxSizeKb / 1024, 1);
            $validator->errors()->add($key, "The {$label} size must not exceed {$maxMb}MB.");
        }
    }
}
