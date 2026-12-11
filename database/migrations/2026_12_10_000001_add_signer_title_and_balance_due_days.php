<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The signer's title on this booking, printed in the contract's
        // signature block, e.g. "President/CEO".
        Schema::table('booking_contacts', function (Blueprint $table) {
            $table->string('title')->nullable()->after('role');
        });

        // Days before the performance the balance is due; 0 is the day of the
        // performance. Null keeps the standard ten days.
        Schema::table('contracts', function (Blueprint $table) {
            $table->unsignedSmallInteger('balance_due_days')->nullable()->after('buyer_name_override');
        });
    }

    public function down(): void
    {
        Schema::table('booking_contacts', function (Blueprint $table) {
            $table->dropColumn('title');
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('balance_due_days');
        });
    }
};
