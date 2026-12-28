<?php

use App\Http\Controllers\Admin\ChatController;
use App\Http\Controllers\Admin\CityController;
use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\ApplicationFormController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserPermissionController;
use App\Http\Controllers\Admin\LeadController;
use App\Http\Controllers\Admin\LeadQueryController;
use App\Http\Controllers\Admin\RoughLeadController;
use App\Http\Controllers\Admin\VisitController;
use App\Http\Controllers\Admin\LoanProductController;
use App\Http\Controllers\Admin\CustomerConstitutionController;
use App\Http\Controllers\Admin\AssessmentYearController;
use App\Http\Controllers\Admin\BankController;
use App\Http\Controllers\Admin\ContactEnquiryController;
use App\Http\Controllers\Admin\DocumentTypeController;
use App\Http\Controllers\Admin\PendencyController;
use Illuminate\Support\Facades\Route;

// Role & Permission management, and per-user direct permissions.
// Authorization is enforced per-action in the controllers via Policies
// (App\Policies\RolePolicy / App\Policies\UserPolicy) — Admin only.
Route::middleware('auth')->prefix('admin')->name('admin.')->group(function () {
    // Uploaded / generated files (storage/app/public): only through here, with an access check —
    // there is no public/storage link. Storage::disk('public')->url() points at this route.
    Route::get('files/{path}', [\App\Http\Controllers\Admin\StoredFileController::class, 'show'])
        ->where('path', '.*')
        ->name('files.show');

    // Topbar bell: each user's own lead alerts (transfers, send-backs, queries, deadlines).
    Route::get('notifications/feed', [\App\Http\Controllers\Admin\NotificationController::class, 'feed'])->name('notifications.feed');
    Route::get('notifications/{id}/open', [\App\Http\Controllers\Admin\NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/read-all', [\App\Http\Controllers\Admin\NotificationController::class, 'readAll'])->name('notifications.read-all');

    // Employee chat — open to every signed-in employee (no permission needed).
    Route::get('chat', [ChatController::class, 'index'])->name('chat.index');
    Route::get('chat/contacts', [ChatController::class, 'contacts'])->name('chat.contacts');
    Route::get('chat/unread', [ChatController::class, 'unread'])->name('chat.unread');
    Route::get('chat/{user}/messages', [ChatController::class, 'messages'])->name('chat.messages');
    Route::post('chat/{user}/messages', [ChatController::class, 'send'])
        ->middleware('throttle:60,1')
        ->name('chat.send');

    Route::resource('roles', RoleController::class)
        ->except(['show', 'destroy']);

    Route::patch('roles/{role}/toggle-status', [RoleController::class, 'toggleStatus'])
        ->name('roles.toggle-status');

    Route::get('users', [UserPermissionController::class, 'index'])->name('users.index');
    Route::get('users/{user}/permissions', [UserPermissionController::class, 'edit'])->name('users.permissions.edit');
    Route::put('users/{user}/permissions', [UserPermissionController::class, 'update'])->name('users.permissions.update');

    // Employee Management. Every action is additionally gated inside
    // EmployeeController via $this->authorize('employees.*') — the granular
    // permissions created in Step 3 — so access works for any user holding
    // that permission, not just a hardcoded "Admin" role check.
    Route::resource('employees', EmployeeController::class)
        ->except(['show'])
        ->parameters(['employees' => 'employee']);
    Route::get('employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
    Route::patch('employees/{employee}/toggle-status', [EmployeeController::class, 'toggleStatus'])
        ->name('employees.toggle-status');

    // Agent Management. Every action is additionally gated inside
    // AgentController via $this->authorize('agent.*')
    Route::resource('agents', AgentController::class)
        ->except(['show'])
        ->parameters(['agents' => 'agent']);
    Route::get('agents/{agent}', [AgentController::class, 'show'])->name('agents.show');
    Route::patch('agents/{agent}/toggle-status', [AgentController::class, 'toggleStatus'])
        ->name('agents.toggle-status');

    // City Management. Gated by city.* permissions inside CityController.
    // City Management. Gated by city.* permissions inside CityController.
    Route::resource('cities', CityController::class)
        ->except(['show'])
        ->parameters(['cities' => 'city']);
    Route::patch('cities/{city}/toggle-status', [CityController::class, 'toggleStatus'])
        ->name('cities.toggle-status');

    // Lead Management
    Route::post('leads/{lead}/assign', [LeadController::class, 'assign'])->name('leads.assign');
    Route::post('leads/{lead}/status', [LeadController::class, 'updateStatus'])->name('leads.status');
    Route::post('leads/{lead}/roles/{role}/assign', [LeadController::class, 'assignRole'])->name('leads.roles.assign');
    Route::post('leads/{lead}/submit-role', [LeadController::class, 'submitRole'])->name('leads.submit-role');
    Route::post('leads/{lead}/send-back', [LeadController::class, 'sendBack'])->name('leads.send-back');

    // Query module: leads with queries, raising queries, changing their status (rules in LeadQueryService).
    Route::get('queries', [LeadQueryController::class, 'index'])->name('queries.index');
    Route::get('queries/{lead}', [LeadQueryController::class, 'show'])->name('queries.show');
    Route::post('queries/{lead}', [LeadQueryController::class, 'store'])->name('queries.store');
    Route::patch('queries/{lead}/{query}/status', [LeadQueryController::class, 'updateStatus'])->name('queries.status');
    Route::post('leads/inspection-remarks/preview', [LeadController::class, 'previewInspectionRemarks'])->name('leads.inspection-remarks.preview');

    // Deleted (soft-deleted) leads: who deleted them and why, and Restore.
    Route::get('leads-deleted', [\App\Http\Controllers\Admin\DeletedLeadController::class, 'index'])->name('leads.deleted');
    Route::post('leads-deleted/{id}/restore', [\App\Http\Controllers\Admin\DeletedLeadController::class, 'restore'])->whereNumber('id')->name('leads.restore');

    Route::resource('leads', LeadController::class)
        ->parameters(['leads' => 'lead']);

    // Pendency: a read-only, computed-on-request view over existing Lead data (see
    // PendencyService) — no new tables, no data entered here.
    Route::get('pendency', [PendencyController::class, 'index'])->name('pendency.index');
    Route::get('pendency/{lead}', [PendencyController::class, 'show'])->name('pendency.show');

    Route::get('leads/{lead}/documents/{document}/download', [LeadController::class, 'downloadDocument'])->name('leads.documents.download');
    Route::delete('leads/{lead}/documents/{document}', [LeadController::class, 'deleteDocument'])->name('leads.documents.destroy');
    Route::get('leads/{lead}/bank-visit-files/{file}', [LeadController::class, 'downloadBankVisitFile'])->name('leads.bank-visit-files.download');
    Route::delete('leads/{lead}/bank-visit-files/{file}', [LeadController::class, 'deleteBankVisitFile'])->name('leads.bank-visit-files.destroy');
    Route::get('leads/{lead}/disbursements/{disbursement}/quotation', [LeadController::class, 'downloadDisbursementQuotation'])->name('leads.disbursements.quotation');
    Route::get('leads/{lead}/tab-files/{file}', [LeadController::class, 'downloadTabFile'])->name('leads.tab-files.download');
    Route::delete('leads/{lead}/tab-files/{file}', [LeadController::class, 'deleteTabFile'])->name('leads.tab-files.destroy');
    Route::post('leads/{lead}/inspection-sheet/generate', [LeadController::class, 'generateInspectionSheet'])->name('leads.inspection-sheet.generate');
    Route::get('leads/{lead}/inspection-sheet/pdf', [LeadController::class, 'downloadInspectionSheetPdf'])->name('leads.inspection-sheet.pdf');
    Route::post('leads/{lead}/cma/generate', [LeadController::class, 'generateCma'])->name('leads.cma.generate');
    Route::get('leads/{lead}/cma', [LeadController::class, 'downloadCma'])->name('leads.cma.download');
    Route::post('leads/{lead}/dpr/generate', [LeadController::class, 'generateDpr'])->name('leads.dpr.generate');
    Route::get('leads/{lead}/dpr', [LeadController::class, 'downloadDpr'])->name('leads.dpr.download');
    Route::post('leads/{lead}/or/generate', [LeadController::class, 'generateOr'])->name('leads.or.generate');
    Route::get('leads/{lead}/or', [LeadController::class, 'downloadOr'])->name('leads.or.download');
    Route::post('leads/{lead}/sbi-stock-statement/generate', [LeadController::class, 'generateSbiStockStatement'])->name('leads.sbi-stock-statement.generate');
    Route::get('leads/{lead}/sbi-stock-statement', [LeadController::class, 'downloadSbiStockStatement'])->name('leads.sbi-stock-statement.download');
    Route::get('leads/{lead}/application-form', [ApplicationFormController::class, 'show'])->name('leads.application-form.show');
    Route::post('leads/{lead}/application-form/generate', [ApplicationFormController::class, 'generate'])->name('leads.application-form.generate');
    Route::get('leads/{lead}/application-form/download', [ApplicationFormController::class, 'download'])->name('leads.application-form.download');
    Route::get('leads/{lead}/download-all', [LeadController::class, 'downloadAllDocuments'])->name('leads.download-all');
    Route::get('leads/{lead}/uploaded-documents/download-all', [LeadController::class, 'downloadAllUploadedDocuments'])->name('leads.uploaded-documents.download-all');

    Route::post('leads/{lead}/visits', [VisitController::class, 'store'])->name('leads.visits.store');
    Route::put('leads/{lead}/visits/{visit}', [VisitController::class, 'update'])->name('leads.visits.update');

    // Rough Leads — quick initial enquiry records, convertible into Main Leads.
    Route::get('rough-leads/{rough_lead}/convert', [RoughLeadController::class, 'convertForm'])->name('rough-leads.convert.form');
    Route::post('rough-leads/{rough_lead}/convert', [RoughLeadController::class, 'convert'])->name('rough-leads.convert');
    Route::post('rough-leads/{rough_lead}/status', [RoughLeadController::class, 'updateStatus'])->name('rough-leads.status');
    Route::resource('rough-leads', RoughLeadController::class)
        ->parameters(['rough-leads' => 'rough_lead']);

    // Loan Products Management
    Route::patch('loan-products/{loan_product}/toggle-status', [LoanProductController::class, 'toggleStatus'])->name('loan-products.toggle-status');
    Route::get('loan-products/{loan_product}/config', [LoanProductController::class, 'editConfig'])->name('loan-products.config.edit');
    Route::post('loan-products/{loan_product}/config', [LoanProductController::class, 'updateConfig'])->name('loan-products.config.update');
    Route::resource('loan-products', LoanProductController::class)->parameters(['loan-products' => 'loan_product']);

    // Customer Constitutions Management
    Route::patch('constitutions/{constitution}/toggle-status', [CustomerConstitutionController::class, 'toggleStatus'])->name('constitutions.toggle-status');
    Route::resource('constitutions', CustomerConstitutionController::class);

    // Assessment Years Management
    Route::patch('assessment-years/{assessment_year}/toggle-status', [AssessmentYearController::class, 'toggleStatus'])->name('assessment-years.toggle-status');
    Route::resource('assessment-years', AssessmentYearController::class)->except(['show'])->parameters(['assessment-years' => 'assessment_year']);

    // Banks Management
    Route::patch('banks/{bank}/toggle-status', [BankController::class, 'toggleStatus'])->name('banks.toggle-status');
    Route::resource('banks', BankController::class)->except(['show']);

    // Document Master Management
    Route::patch('document-types/{document_type}/toggle-status', [DocumentTypeController::class, 'toggleStatus'])->name('document-types.toggle-status');
    Route::resource('document-types', DocumentTypeController::class)->except(['show'])->parameters(['document-types' => 'document_type']);

    // Contact Enquiries Management
    Route::post('contact-enquiries/{contact_enquiry}/status', [ContactEnquiryController::class, 'updateStatus'])->name('contact-enquiries.status');
    Route::resource('contact-enquiries', ContactEnquiryController::class)
        ->except(['create', 'store', 'edit'])
        ->parameters(['contact-enquiries' => 'contact_enquiry']);
});
