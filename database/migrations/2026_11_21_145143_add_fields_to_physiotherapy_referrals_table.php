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
        Schema::table('physiotherapy_referrals', function (Blueprint $table) {
            $table->string('referral_number', 40)->nullable()->unique()->after('id');
            $table->unsignedBigInteger('appointment_id')->nullable()->change();
            $table->unsignedBigInteger('referring_doctor_id')->nullable()->change();
            $table->string('referred_by', 255)->nullable()->after('referring_doctor_id');
            $table->date('referral_date')->nullable()->after('assigned_physio_id');
            $table->text('clinical_remarks')->nullable()->after('treatment_instructions');
            $table->timestamp('treatment_completed_at')->nullable()->after('completion_notes');
            $table->timestamp('closed_at')->nullable()->after('completed_at');
            $table->foreignId('closed_by')->nullable()->after('completed_by')->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->after('closed_by')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('physiotherapy_referrals', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropForeign(['closed_by']);
            $table->dropColumn([
                'referral_number',
                'referred_by',
                'referral_date',
                'clinical_remarks',
                'treatment_completed_at',
                'closed_at',
                'closed_by',
                'created_by',
            ]);
        });
    }
};
