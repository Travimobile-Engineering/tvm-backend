<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `pending_activation` is 18 characters but the column was created as
     * varchar(16), which breaks officer provisioning on MySQL (strict mode).
     */
    public function up(): void
    {
        Schema::table('emf_officers', function (Blueprint $table): void {
            $table->string('status', 32)->default('off_duty')->change();
        });
    }

    public function down(): void
    {
        Schema::table('emf_officers', function (Blueprint $table): void {
            $table->string('status', 16)->default('off_duty')->change();
        });
    }
};
