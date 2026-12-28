<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files of the Bank Visit tab: the Pre Sanction PDF (one per lead) and any number of visit
     * photos. Kept apart from lead_documents so they follow the Bank Visit tab's permissions,
     * not the Documents tab's, and don't show up in the Documents checklist.
     */
    public function up(): void
    {
        Schema::create('lead_bank_visit_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->string('kind', 30); // pre_sanction_pdf | photo
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_bank_visit_files');
    }
};
