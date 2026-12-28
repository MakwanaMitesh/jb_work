<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files uploaded into a lead tab's own upload slots (LeadTabFileSlots), e.g. Post Inspection's
     * invoice / report / completion certificate / balance sheet. `tab` is the LeadTabs key, so each
     * file follows that tab's permissions.
     */
    public function up(): void
    {
        Schema::create('lead_tab_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->string('tab', 50);
            $table->string('slot', 50);
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lead_id', 'tab', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_tab_files');
    }
};
