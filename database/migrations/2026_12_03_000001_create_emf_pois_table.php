<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emf_pois', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('category', 24);
            $table->string('name');
            $table->string('state_code', 8)->nullable();
            $table->string('lga_id', 64)->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->string('address')->nullable();
            $table->string('source', 32)->default('manual');
            $table->string('source_ref', 128)->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('state_code')->references('code')->on('emf_states')->nullOnDelete();
            $table->foreign('lga_id')->references('id')->on('emf_lgas')->nullOnDelete();
            $table->unique(['source', 'source_ref']);
            $table->index(['state_code', 'category', 'is_active']);
            $table->index(['latitude', 'longitude']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emf_pois');
    }
};
