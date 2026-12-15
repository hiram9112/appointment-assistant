<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('appointment_audits', function (Blueprint $table) {
            $table->unique(['appointment_id', 'id']);
        });

        Schema::create('appointment_calendar_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->unique()->constrained();
            $table->foreignId('desired_audit_id');
            $table->foreignId('last_synced_audit_id')->nullable();
            $table->string('calendar_id')->collation('C')->nullable();
            $table->string('event_id')->collation('C')->nullable();
            $table->text('etag')->nullable();
            $table->string('representation_state', 16)->default('absent');
            $table->string('state', 16)->default('pending');
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('claimed_until')->nullable();
            $table->foreignId('claimed_audit_id')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->jsonb('in_flight_operation')->nullable();
            $table->bigInteger('in_flight_audit_id')->nullable()
                ->storedAs("(in_flight_operation->>'audit_id')::bigint");
            $table->timestampTz('last_synced_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();

            foreach (['desired_audit_id', 'last_synced_audit_id', 'claimed_audit_id', 'in_flight_audit_id'] as $auditColumn) {
                $table->foreign(['appointment_id', $auditColumn], "calendar_sync_{$auditColumn}_foreign")
                    ->references(['appointment_id', 'id'])->on('appointment_audits');
            }

            $table->unique(['calendar_id', 'event_id']);
            $table->index(['state', 'next_attempt_at', 'id']);
            $table->index(['state', 'claimed_until', 'id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE appointment_calendar_syncs
                ADD CONSTRAINT calendar_sync_state_valid CHECK (state IN ('pending', 'syncing', 'synced', 'failed')),
                ADD CONSTRAINT calendar_sync_representation_valid CHECK (
                    (representation_state = 'absent' AND calendar_id IS NULL AND event_id IS NULL AND etag IS NULL)
                    OR (representation_state IN ('allocated', 'present')
                        AND calendar_id IS NOT NULL AND calendar_id <> '' AND lower(calendar_id) <> 'primary'
                        AND calendar_id !~ '[[:space:][:cntrl:]]'
                        AND event_id IS NOT NULL AND event_id <> ''
                        AND (etag IS NULL OR (representation_state = 'present' AND etag <> '')))
                ),
                ADD CONSTRAINT calendar_sync_claim_valid CHECK (
                    (state = 'syncing' AND claim_token IS NOT NULL AND claimed_until IS NOT NULL AND claimed_audit_id IS NOT NULL)
                    OR (state <> 'syncing' AND claim_token IS NULL AND claimed_until IS NULL AND claimed_audit_id IS NULL)
                ),
                ADD CONSTRAINT calendar_sync_retry_valid CHECK (
                    attempt_count >= 0 AND (next_attempt_at IS NULL OR state = 'pending')
                ),
                ADD CONSTRAINT calendar_sync_completion_valid CHECK (
                    (last_synced_audit_id IS NULL) = (last_synced_at IS NULL)
                    AND (state <> 'synced' OR (
                        last_synced_audit_id IS NOT DISTINCT FROM desired_audit_id
                        AND representation_state <> 'allocated' AND in_flight_operation IS NULL
                    ))
                ),
                ADD CONSTRAINT calendar_sync_operation_valid CHECK (
                    CASE
                        WHEN in_flight_operation IS NULL THEN true
                        WHEN jsonb_typeof(in_flight_operation) <> 'object' THEN false
                        ELSE (
                            in_flight_operation - ARRAY[
                                'operation_id', 'type', 'calendar_id', 'event_id', 'audit_id',
                                'expected_etag', 'started_at', 'deadline_at'
                            ] = '{}'::jsonb
                            AND jsonb_typeof(in_flight_operation->'operation_id') = 'string'
                            AND in_flight_operation->>'operation_id' <> ''
                            AND in_flight_operation->>'type' IN ('insert_event', 'update_event', 'delete_event')
                            AND calendar_id IS NOT NULL AND event_id IS NOT NULL
                            AND jsonb_typeof(in_flight_operation->'calendar_id') = 'string'
                            AND jsonb_typeof(in_flight_operation->'event_id') = 'string'
                            AND in_flight_operation->>'calendar_id' = calendar_id
                            AND in_flight_operation->>'event_id' = event_id
                            AND jsonb_typeof(in_flight_operation->'audit_id') = 'number'
                            AND in_flight_audit_id > 0
                            AND CASE
                                WHEN jsonb_typeof(in_flight_operation->'started_at') = 'number'
                                    AND in_flight_operation->>'started_at' ~ '^[1-9][0-9]*$'
                                    AND jsonb_typeof(in_flight_operation->'deadline_at') = 'number'
                                    AND in_flight_operation->>'deadline_at' ~ '^[1-9][0-9]*$'
                                THEN (in_flight_operation->>'deadline_at')::numeric > (in_flight_operation->>'started_at')::numeric
                                ELSE false
                            END
                            AND CASE WHEN in_flight_operation->>'type' = 'insert_event'
                                THEN in_flight_operation->>'expected_etag' IS NULL
                                ELSE jsonb_typeof(in_flight_operation->'expected_etag') = 'string'
                                    AND in_flight_operation->>'expected_etag' <> ''
                            END
                        ) IS TRUE
                    END
                )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('appointment_calendar_syncs');

        Schema::table('appointment_audits', function (Blueprint $table) {
            $table->dropUnique(['appointment_id', 'id']);
        });
    }
};
