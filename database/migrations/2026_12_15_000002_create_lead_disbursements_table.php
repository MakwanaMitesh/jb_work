<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Disbursement tab: one row per payment made for the lead — UTR, when, how much, to which
     * vendor (name + GSTIN) and the vendor's quotation file.
     */
    public function up(): void
    {
        Schema::create('lead_disbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->string('utr_number', 50);
            $table->dateTime('disbursed_at');
            $table->decimal('amount', 15, 2);
            $table->string('vendor_name', 150)->nullable();
            $table->string('vendor_gst_number', 15)->nullable();
            $table->string('quotation_path')->nullable();
            $table->string('quotation_original_name')->nullable();
            $table->string('quotation_mime_type')->nullable();
            $table->unsignedBigInteger('quotation_file_size')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_id', 'disbursed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_disbursements');
    }
};
