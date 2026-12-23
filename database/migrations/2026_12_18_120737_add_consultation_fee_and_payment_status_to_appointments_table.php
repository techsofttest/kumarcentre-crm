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
        Schema::table('appointments', function (Blueprint $table) {
            $table->decimal('consultation_fee', 10, 2)->default(0.00)->after('end_time');
            $table->string('payment_status', 30)->default('not_required')->after('consultation_fee')->index();
            $table->decimal('paid_amount', 10, 2)->default(0.00)->after('payment_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['payment_status']);
            $table->dropColumn(['consultation_fee', 'payment_status', 'paid_amount']);
        });
    }
};
