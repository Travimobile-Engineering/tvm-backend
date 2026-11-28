<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('npis_protocol_categories')->update(['photo_required' => true]);
    }

    public function down(): void
    {
        // Photo requirements are now universal; do not restore old
        // per-category values on rollback.
    }
};
