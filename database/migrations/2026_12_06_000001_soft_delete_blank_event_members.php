<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Clearing a roster slot from the mobile app used to blank the EventMember
 * row in place instead of removing it, leaving a nameless member that the
 * web app shows as "Unknown". Soft-delete those leftovers; the mobile roster
 * re-synthesizes the empty slot from the roster.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('event_members')
            ->whereNull('deleted_at')
            ->whereNull('user_id')
            ->whereNull('roster_member_id')
            ->where(fn ($q) => $q->whereNull('name')->orWhere('name', ''))
            ->where(fn ($q) => $q->whereNull('email')->orWhere('email', ''))
            ->update(['deleted_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Irreversible: the blanked rows carried no data worth restoring.
    }
};
