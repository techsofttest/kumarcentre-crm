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
            $table->foreignId('assigned_physio_id')
                ->nullable()
                ->after('doctor_id')
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('reminder_response_at')
                ->nullable()
                ->after('reminder_response');

            $table->text('physio_completion_notes')
                ->nullable()
                ->after('internal_notes');

            $table->foreignId('completed_by')
                ->nullable()
                ->after('completed_at')
                ->constrained('users')
                ->nullOnDelete();

            $table->index('assigned_physio_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropForeign(['assigned_physio_id']);
            $table->dropForeign(['completed_by']);
            $table->dropIndex(['assigned_physio_id']);
            $table->dropColumn([
                'assigned_physio_id',
                'reminder_response_at',
                'physio_completion_notes',
                'completed_by',
            ]);
        });
    }
};
