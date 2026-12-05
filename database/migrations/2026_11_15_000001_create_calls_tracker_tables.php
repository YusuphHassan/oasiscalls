<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('phone_number')->nullable();
            $table->string('pairing_code', 6)->unique();
            $table->string('device_uuid')->nullable()->index();
            $table->string('device_model')->nullable();
            $table->string('tracked_sim_slot')->default('BOTH');
            $table->string('api_token', 80)->nullable()->unique();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamps();
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->string('name');
            $table->string('phone_number');
            $table->string('normalized_phone')->index();
            $table->string('stage')->default('NEW');
            $table->text('notes')->nullable();
            $table->string('assigned_campaign')->nullable();
            $table->bigInteger('next_followup_at')->nullable();
            $table->timestamps();
        });

        Schema::create('call_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete();
            $table->string('sync_hash', 64)->unique();
            $table->string('client_phone')->index();
            $table->string('normalized_phone')->index();
            $table->string('contact_name')->nullable();
            $table->string('call_type');
            $table->bigInteger('duration_seconds')->default(0);
            $table->bigInteger('call_timestamp')->index();
            $table->integer('sim_slot_index')->default(0);
            $table->string('sim_slot_label')->default('SIM 1');
            $table->boolean('is_resolved')->default(false)->index();
            $table->string('disposition_tag')->nullable();
            $table->text('note')->nullable();
            $table->bigInteger('follow_up_timestamp')->nullable();
            $table->text('local_recording_uri')->nullable();
            $table->text('cloud_recording_url')->nullable();
            $table->timestamps();
        });

        Schema::create('call_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('call_log_id')->constrained('call_logs')->cascadeOnDelete();
            $table->string('sync_hash', 64)->index();
            $table->text('note_text')->nullable();
            $table->string('disposition_tag')->nullable();
            $table->bigInteger('follow_up_timestamp')->nullable();
            $table->timestamps();
        });

        if (!Schema::hasTable('personal_access_tokens')) {
            Schema::create('personal_access_tokens', function (Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('call_notes');
        Schema::dropIfExists('call_logs');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('agents');
        Schema::dropIfExists('tenants');
        Schema::dropIfExists('personal_access_tokens');
    }
};
