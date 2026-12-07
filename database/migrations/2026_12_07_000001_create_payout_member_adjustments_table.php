<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-person payout adjustments on a booking (a tip, double pay for covering
 * a second part, a correction). Unlike payout_adjustments, which change the
 * booking's gross, each row moves money to one person and records where that
 * money comes from (see App\Models\PayoutMemberAdjustment::SOURCES).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payout_member_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payout_id')->constrained('payouts')->cascadeOnDelete();
            // Recipient. event_member_id is the row picked in the UI; the
            // identity columns are a snapshot used to match the person in the
            // calculated payout, so the adjustment survives roster churn.
            $table->foreignId('event_member_id')->nullable()->constrained('event_members')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('roster_member_id')->nullable()->constrained('roster_members')->nullOnDelete();
            $table->string('recipient_name');
            $table->bigInteger('amount'); // cents, signed
            $table->string('source', 32);
            $table->string('source_node_id')->nullable();
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_member_adjustments');
    }
};
