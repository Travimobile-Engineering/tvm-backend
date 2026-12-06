<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('emf_alert_reads')) {
            return;
        }

        Schema::create('emf_alert_reads', function (Blueprint $table): void {
            $table->id();
            $table->string('alert_id', 64);
            $table->string('officer_id', 64);
            $table->timestamp('read_at');
            $table->timestamps();

            $table->foreign('alert_id')->references('id')->on('emf_alerts')->cascadeOnDelete();
            $table->foreign('officer_id')->references('id')->on('emf_officers')->cascadeOnDelete();
            $table->unique(['alert_id', 'officer_id']);
            $table->index(['officer_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emf_alert_reads');
    }
};
