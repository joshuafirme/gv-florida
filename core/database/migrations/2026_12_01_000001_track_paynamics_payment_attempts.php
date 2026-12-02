<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->string('paynamics_request_id', 100)->nullable()->index();
            $table->text('booking_review_reason')->nullable();
            $table->timestamp('paynamics_checked_at')->nullable()->index();
        });

        Schema::create('paynamics_payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deposit_id')->constrained()->cascadeOnDelete();
            $table->string('request_id', 100)->unique();
            $table->string('status', 20)->default('initiated');
            $table->string('response_code', 30)->nullable();
            $table->string('pay_reference')->nullable()->index();
            $table->string('pmethod')->nullable();
            $table->string('pchannel')->nullable();
            $table->decimal('amount', 28, 8);
            $table->string('currency', 10);
            $table->json('response')->nullable();
            $table->text('review_reason')->nullable();
            $table->unsignedBigInteger('reconciled_by_admin_id')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paynamics_payment_attempts');
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropIndex(['paynamics_request_id']);
            $table->dropIndex(['paynamics_checked_at']);
            $table->dropColumn(['paynamics_request_id', 'booking_review_reason', 'paynamics_checked_at']);
        });
    }
};
