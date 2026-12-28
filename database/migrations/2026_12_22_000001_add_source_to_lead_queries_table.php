<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which lead tab a query was raised from: Visit Query or File Submit (LeadQuery::SOURCES). Queries
 * from both go the same way — to the role that owns the module — and are all listed in the Query
 * module; each tab lists, and is coloured by, its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_queries', function (Blueprint $table) {
            $table->string('source', 30)->default('visit_query')->after('lead_id');
            $table->index(['lead_id', 'source']);
        });
    }

    public function down(): void
    {
        Schema::table('lead_queries', function (Blueprint $table) {
            $table->dropIndex(['lead_id', 'source']);
            $table->dropColumn('source');
        });
    }
};
