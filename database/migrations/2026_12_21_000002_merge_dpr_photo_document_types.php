<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * "DPR - Machinery Photos" and "DPR - Final Product Photos" were the same thing: keep one, named
     * "DPR" (code machinery_photos, which the DPR generator reads), and remove the other. Files already
     * uploaded under the removed type are moved to "DPR" first — lead_documents cascade on delete.
     */
    public function up(): void
    {
        $keep = DB::table('document_types')->where('code', 'machinery_photos')->value('id');
        $drop = DB::table('document_types')->where('code', 'final_product_photos')->value('id');

        if ($keep) {
            DB::table('document_types')->where('id', $keep)->update([
                'name' => 'DPR',
                'description' => 'Photographs for the DPR (machinery / final products), placed in the DPR report.',
                'updated_at' => now(),
            ]);
        }
        if ($drop) {
            if ($keep) {
                DB::table('lead_documents')->where('document_type_id', $drop)->update(['document_type_id' => $keep, 'updated_at' => now()]);
            }
            DB::table('document_types')->where('id', $drop)->delete();
        }
    }

    public function down(): void
    {
        DB::table('document_types')->where('code', 'machinery_photos')->update([
            'name' => 'DPR - Machinery Photos',
            'description' => 'Photographs of the new machinery, placed in the DPR.',
            'updated_at' => now(),
        ]);
        if (! DB::table('document_types')->where('code', 'final_product_photos')->exists()) {
            DB::table('document_types')->insert([
                'name' => 'DPR - Final Product Photos', 'code' => 'final_product_photos',
                'description' => 'Photographs of the final products, placed in the DPR.', 'is_required' => false,
                'has_front_back' => false, 'allow_multiple' => true, 'allowed_file_types' => json_encode(['jpg', 'jpeg', 'png']),
                'max_file_size_kb' => 10240, 'sort_order' => 19, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
