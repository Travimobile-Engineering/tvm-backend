<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emf_alerts', function (Blueprint $table): void {
            $table->string('severity', 16)->nullable()->after('type');
            $table->decimal('latitude', 10, 7)->nullable()->after('lga_id');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');

            $table->index(['state_code', 'updated_at'], 'emf_alerts_state_updated_index');
            $table->index(['status', 'severity', 'detected_at'], 'emf_alerts_status_severity_index');
        });
    }

    public function down(): void
    {
        Schema::table('emf_alerts', function (Blueprint $table): void {
            $table->dropIndex('emf_alerts_state_updated_index');
            $table->dropIndex('emf_alerts_status_severity_index');
            $table->dropColumn(['severity', 'latitude', 'longitude']);
        });
    }
};
