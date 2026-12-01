<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addDeviceColumns();
        $this->addManifestColumns();
        $this->addPassengerColumns();
        $this->createOfficerRequestsTable();
        $this->createAuthChallengesTable();
        $this->createPasskeysTable();
    }

    public function down(): void
    {
        Schema::dropIfExists('emf_passkeys');
        Schema::dropIfExists('emf_auth_challenges');
        Schema::dropIfExists('emf_officer_requests');

        if (Schema::hasTable('emf_manifest_passengers')) {
            Schema::table('emf_manifest_passengers', function (Blueprint $table): void {
                if (Schema::hasColumn('emf_manifest_passengers', 'room')) {
                    $table->dropColumn(['room', 'check_in_at', 'check_out_at']);
                }
            });
        }

        if (Schema::hasTable('emf_manifests')) {
            Schema::table('emf_manifests', function (Blueprint $table): void {
                if (Schema::hasColumn('emf_manifests', 'vehicle_type')) {
                    $table->dropColumn(['vehicle_type', 'property_type']);
                }
            });
        }

        if (Schema::hasTable('emf_devices')) {
            Schema::table('emf_devices', function (Blueprint $table): void {
                if (Schema::hasColumn('emf_devices', 'device_key_hash')) {
                    $table->dropColumn(['device_key_hash', 'device_key_expires_at', 'last_seen_at', 'metadata']);
                }
            });
        }
    }

    private function addDeviceColumns(): void
    {
        if (! Schema::hasTable('emf_devices')) {
            return;
        }

        Schema::table('emf_devices', function (Blueprint $table): void {
            if (! Schema::hasColumn('emf_devices', 'device_key_hash')) {
                $table->string('device_key_hash', 64)->nullable();
                $table->timestamp('device_key_expires_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->json('metadata')->nullable();
            }
        });
    }

    private function addManifestColumns(): void
    {
        if (! Schema::hasTable('emf_manifests')) {
            return;
        }

        Schema::table('emf_manifests', function (Blueprint $table): void {
            if (! Schema::hasColumn('emf_manifests', 'vehicle_type')) {
                $table->string('vehicle_type', 64)->nullable();
                $table->string('property_type', 64)->nullable();
            }
        });
    }

    private function addPassengerColumns(): void
    {
        if (! Schema::hasTable('emf_manifest_passengers')) {
            return;
        }

        Schema::table('emf_manifest_passengers', function (Blueprint $table): void {
            if (! Schema::hasColumn('emf_manifest_passengers', 'room')) {
                $table->string('room', 16)->nullable();
                $table->timestamp('check_in_at')->nullable();
                $table->timestamp('check_out_at')->nullable();
            }
        });
    }

    private function createOfficerRequestsTable(): void
    {
        if (Schema::hasTable('emf_officer_requests')) {
            return;
        }

        Schema::create('emf_officer_requests', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('officer_id', 64);
            $table->string('request_type', 32);
            $table->string('status', 24)->default('pending');
            $table->string('subject');
            $table->text('message')->nullable();
            $table->json('payload')->nullable();
            $table->string('reviewed_by', 64)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->foreign('officer_id')->references('id')->on('emf_officers')->cascadeOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('emf_officers')->nullOnDelete();
            $table->index(['officer_id', 'request_type', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    private function createAuthChallengesTable(): void
    {
        if (Schema::hasTable('emf_auth_challenges')) {
            return;
        }

        Schema::create('emf_auth_challenges', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('officer_id', 64)->nullable();
            $table->string('type', 32);
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('payload')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->foreign('officer_id')->references('id')->on('emf_officers')->cascadeOnDelete();
            $table->index(['officer_id', 'type', 'consumed_at']);
            $table->index('expires_at');
        });
    }

    private function createPasskeysTable(): void
    {
        if (Schema::hasTable('emf_passkeys')) {
            return;
        }

        Schema::create('emf_passkeys', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->string('officer_id', 64);
            $table->string('credential_id', 512)->unique();
            $table->text('public_key');
            $table->string('algorithm', 32)->default('ES256');
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->json('transports')->nullable();
            $table->string('aaguid', 64)->nullable();
            $table->string('device_name')->nullable();
            $table->boolean('backed_up')->default(false);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->foreign('officer_id')->references('id')->on('emf_officers')->cascadeOnDelete();
            $table->index(['officer_id', 'last_used_at']);
        });
    }
};
