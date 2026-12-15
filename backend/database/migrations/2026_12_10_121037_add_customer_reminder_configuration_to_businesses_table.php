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
        Schema::table('businesses', function (Blueprint $table) {
            $table->boolean('customer_reminders_enabled')->default(false);
            $table->integer('customer_reminder_minutes')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE businesses
                ADD CONSTRAINT businesses_customer_reminder_policy_valid CHECK (
                    (customer_reminder_minutes IS NULL OR customer_reminder_minutes > 0)
                    AND (NOT customer_reminders_enabled OR customer_reminder_minutes IS NOT NULL)
                )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE businesses DROP CONSTRAINT businesses_customer_reminder_policy_valid');

        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['customer_reminders_enabled', 'customer_reminder_minutes']);
        });
    }
};
