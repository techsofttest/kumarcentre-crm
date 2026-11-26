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
        Schema::create('physio_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->unsignedInteger('session_number');
            $table->foreignId('physiotherapist_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('completed_at')->nullable();
            $table->text('treatment_performed')->nullable();
            $table->text('patient_response')->nullable();
            $table->text('progress_remarks')->nullable();
            $table->text('additional_notes')->nullable();
            $table->string('status', 30)->default('in_progress'); // in_progress, completed, cancelled
            $table->decimal('charge_amount', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['referral_id', 'session_number']);
            $table->index(['referral_id', 'status']);
            $table->index(['physiotherapist_id', 'started_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('physio_sessions');
    }
};
