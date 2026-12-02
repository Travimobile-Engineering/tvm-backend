<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            if (Schema::hasTable('emf_field_checks')) {
                $this->addTypeColumn('emf_field_checks', 'manifest_type', 'manifest_id', 'App\Models\Emf\Manifest');

                Schema::table('emf_field_checks', function (Blueprint $table): void {
                    $table->dropForeign(['manifest_id']);
                });
            }

            if (Schema::hasTable('emf_field_check_seats')) {
                $this->addTypeColumn('emf_field_check_seats', 'passenger_type', 'manifest_passenger_id', 'App\Models\Emf\ManifestPassenger');

                Schema::table('emf_field_check_seats', function (Blueprint $table): void {
                    $table->dropForeign(['manifest_passenger_id']);
                });
            }
        });
    }

    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            if (Schema::hasTable('emf_field_checks') && Schema::hasColumn('emf_field_checks', 'manifest_type')) {
                Schema::table('emf_field_checks', function (Blueprint $table): void {
                    $table->dropColumn('manifest_type');
                });
            }

            if (Schema::hasTable('emf_field_check_seats') && Schema::hasColumn('emf_field_check_seats', 'passenger_type')) {
                Schema::table('emf_field_check_seats', function (Blueprint $table): void {
                    $table->dropColumn('passenger_type');
                });
            }
        });
    }

    private function addTypeColumn(string $table, string $column, string $after, string $defaultType): void
    {
        if (Schema::hasColumn($table, $column)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $after): void {
            $blueprint->string($column, 64)->nullable()->after($after);
        });

        DB::table($table)->whereNull($column)->update([$column => $defaultType]);
    }
};
