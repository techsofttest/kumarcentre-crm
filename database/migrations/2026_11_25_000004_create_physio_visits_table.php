<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('physio_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('physiotherapist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 30)->default('checked_in')->index(); // checked_in, in_progress, completed
            $table->timestamp('checked_in_at');
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['referral_id', 'status']);
        });

        Schema::table('physio_sessions', function (Blueprint $table) {
            $table->foreignId('physio_visit_id')
                ->nullable()
                ->after('referral_id')
                ->constrained('physio_visits')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('physio_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('physio_visit_id');
        });

        Schema::dropIfExists('physio_visits');
    }
};
