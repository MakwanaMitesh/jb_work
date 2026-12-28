<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Every Document Master type is required before a lead leaves the Documents tab's role, except
     * these. GST Certificate is optional here, but becomes required on a lead whose Details Sheet
     * has a GST number (Lead::requiresGstCertificate()).
     */
    private const OPTIONAL = ['caste_certificate', 'gst_certificate', 'ration_card', 'machinery_photos', 'final_product_photos'];

    public function up(): void
    {
        DB::table('document_types')->whereNotIn('code', self::OPTIONAL)->update(['is_required' => true, 'updated_at' => now()]);
        DB::table('document_types')->whereIn('code', self::OPTIONAL)->update(['is_required' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('document_types')->update(['is_required' => false, 'updated_at' => now()]);
    }
};
