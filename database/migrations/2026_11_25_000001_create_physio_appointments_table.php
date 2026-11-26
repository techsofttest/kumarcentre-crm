<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('physio_appointments', function (Blueprint $table) {
            $table->id();
            $table->string('appointment_number', 50)->unique();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('physiotherapist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('appointment_date')->index();
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedInteger('buffer_minutes')->default(10);
            $table->time('reserved_until');
            $table->string('status', 30)->default('scheduled')->index();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('no_show_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['appointment_date', 'status']);
        });

        Schema::table('physio_sessions', function (Blueprint $table) {
            $table->foreignId('physio_appointment_id')
                ->nullable()
                ->unique()
                ->after('referral_id')
                ->constrained('physio_appointments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('physio_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('physio_appointment_id');
        });

        Schema::dropIfExists('physio_appointments');
    }
};
