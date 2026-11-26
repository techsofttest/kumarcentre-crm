<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('physiotherapy_referrals', function (Blueprint $table) {
            $table->decimal('treatment_cost', 10, 2)->nullable()->after('treatment_instructions');
        });

        Schema::create('physio_cost_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->decimal('previous_cost', 10, 2)->nullable();
            $table->decimal('new_cost', 10, 2);
            $table->text('reason');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['referral_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('physio_cost_revisions');

        Schema::table('physiotherapy_referrals', function (Blueprint $table) {
            $table->dropColumn('treatment_cost');
        });
    }
};
