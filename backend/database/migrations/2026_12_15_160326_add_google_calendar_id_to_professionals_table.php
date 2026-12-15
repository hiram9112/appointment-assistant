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
        Schema::table('professionals', function (Blueprint $table) {
            $table->string('google_calendar_id')->collation('C')->nullable()->unique();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE professionals ADD CONSTRAINT professionals_google_calendar_id_valid CHECK (
                google_calendar_id <> ''
                AND lower(google_calendar_id) <> 'primary'
                AND google_calendar_id !~ '[[:space:][:cntrl:]]'
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('professionals', function (Blueprint $table) {
            $table->dropColumn('google_calendar_id');
        });
    }
};
