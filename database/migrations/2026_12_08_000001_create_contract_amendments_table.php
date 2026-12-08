<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An amendment is a short addendum to an already signed booking contract
     * (e.g. "perform 30 minutes longer for an extra $500"). The original
     * contract stays as signed; the amendment is signed on its own and, once
     * signed, its changes are applied to the booking and its events.
     */
    public function up(): void
    {
        Schema::create('contract_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('status')->default('draft'); // draft, sent, completed, cancelled
            $table->json('changeset');
            $table->text('note')->nullable();
            $table->string('asset_url')->nullable();
            $table->string('envelope_id')->nullable()->index();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('signed_at')->nullable();
            $table->timestamps();

            $table->unique(['booking_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_amendments');
    }
};
