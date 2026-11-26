<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('physio_billing_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->string('billing_type', 30); // per_session, package
            $table->decimal('session_charge', 10, 2)->nullable();
            $table->string('package_name', 255)->nullable();
            $table->decimal('package_price', 10, 2)->nullable();
            $table->unsignedInteger('included_sessions')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['referral_id', 'billing_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('physio_billing_plans');
    }
};
