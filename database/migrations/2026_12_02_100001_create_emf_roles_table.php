<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('emf_roles')) {
            Schema::create('emf_roles', function (Blueprint $table): void {
                $table->string('id', 64)->primary();
                $table->string('role_key', 64)->unique();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('category', 64)->nullable();
                $table->json('permissions');
                $table->boolean('is_system')->default(false);
                $table->string('created_by', 64)->nullable();
                $table->timestamps();

                $table->foreign('created_by')->references('id')->on('emf_officers')->nullOnDelete();
                $table->index(['category', 'name']);
            });
        }

        $now = now();
        $roles = (array) config('emf.roles', []);

        foreach ($roles as $key => $role) {
            DB::table('emf_roles')->insertOrIgnore([
                'id' => 'role_'.$key,
                'role_key' => $key,
                'name' => (string) ($role['label'] ?? $key),
                'description' => $role['description'] ?? null,
                'category' => (string) ($role['category'] ?? 'Operations'),
                'permissions' => json_encode(array_values((array) ($role['permissions'] ?? []))),
                'is_system' => true,
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('emf_roles');
    }
};
