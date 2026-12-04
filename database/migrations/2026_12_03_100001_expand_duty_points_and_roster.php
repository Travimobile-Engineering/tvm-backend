<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addDutyPointColumns();
        $this->addRosterColumns();
        $this->createFacilityTable();
        $this->createRosterMemberTable();
    }

    public function down(): void
    {
        Schema::dropIfExists('emf_duty_roster_members');
        Schema::dropIfExists('emf_duty_point_facilities');

        if (Schema::hasTable('emf_duty_roster')) {
            Schema::table('emf_duty_roster', function (Blueprint $table): void {
                if (Schema::hasColumn('emf_duty_roster', 'notes')) {
                    $table->dropColumn(['notes', 'assignment_type', 'shift_label', 'regular_shift', 'metadata']);
                }
            });
        }

        if (Schema::hasTable('emf_duty_points')) {
            Schema::table('emf_duty_points', function (Blueprint $table): void {
                if (Schema::hasColumn('emf_duty_points', 'reference')) {
                    $table->dropColumn(['reference', 'division', 'landmark', 'location_detail']);
                }
            });
        }
    }

    private function addDutyPointColumns(): void
    {
        if (! Schema::hasTable('emf_duty_points')) {
            return;
        }

        Schema::table('emf_duty_points', function (Blueprint $table): void {
            if (! Schema::hasColumn('emf_duty_points', 'reference')) {
                $table->string('reference', 40)->nullable()->unique();
                $table->string('division')->nullable();
                $table->text('landmark')->nullable();
                $table->string('location_detail')->nullable();
            }
        });
    }

    private function addRosterColumns(): void
    {
        if (! Schema::hasTable('emf_duty_roster')) {
            return;
        }

        Schema::table('emf_duty_roster', function (Blueprint $table): void {
            if (! Schema::hasColumn('emf_duty_roster', 'notes')) {
                $table->text('notes')->nullable();
                $table->string('assignment_type', 24)->default('individual');
                $table->string('shift_label')->nullable();
                $table->boolean('regular_shift')->default(false);
                $table->json('metadata')->nullable();
            }
        });
    }

    private function createFacilityTable(): void
    {
        if (Schema::hasTable('emf_duty_point_facilities')) {
            return;
        }

        Schema::create('emf_duty_point_facilities', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('duty_point_id', 64);
            $table->string('name');
            $table->string('address')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('status', 24)->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->foreign('duty_point_id')->references('id')->on('emf_duty_points')->cascadeOnDelete();
            $table->index(['duty_point_id', 'status']);
        });
    }

    private function createRosterMemberTable(): void
    {
        if (Schema::hasTable('emf_duty_roster_members')) {
            return;
        }

        Schema::create('emf_duty_roster_members', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('duty_roster_id', 64);
            $table->string('officer_id', 64);
            $table->string('member_role', 24)->default('officer');
            $table->string('status', 24)->default('assigned');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('duty_roster_id')->references('id')->on('emf_duty_roster')->cascadeOnDelete();
            $table->foreign('officer_id')->references('id')->on('emf_officers')->cascadeOnDelete();
            $table->unique(['duty_roster_id', 'officer_id'], 'emf_roster_member_unique');
            $table->index(['officer_id', 'status']);
        });
    }
};
