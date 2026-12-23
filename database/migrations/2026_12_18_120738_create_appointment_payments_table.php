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
        Schema::create('appointment_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained('appointments')->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained('doctors')->restrictOnDelete();
            $table->foreignId('collected_by')->constrained('users')->restrictOnDelete();
            $table->string('transaction_number', 50)->unique();
            $table->decimal('amount', 10, 2);
            $table->string('payment_method', 40);
            $table->string('reference_number', 100)->nullable();
            $table->string('collection_stage', 20);
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamp('paid_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['appointment_id', 'paid_at']);
            $table->index(['collection_stage', 'paid_at']);
            $table->index(['payment_method', 'paid_at']);
            $table->index(['doctor_id', 'paid_at']);
            $table->index(['collected_by', 'paid_at']);
            $table->index('paid_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('appointment_payments');
    }
};
