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
        Schema::create('whatsapp_message_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')
                ->constrained('appointments')
                ->cascadeOnDelete();
            $table->string('message_type', 50); // confirmation, reminder, update
            $table->string('recipient_phone', 20);
            $table->string('wa_message_id', 255)->nullable()->index();
            $table->string('status', 50)->default('queued'); // queued, sent, delivered, read, failed
            $table->text('payload')->nullable();
            $table->text('error_details')->nullable();
            $table->timestamps();

            $table->index(['appointment_id', 'message_type']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_logs');
    }
};
