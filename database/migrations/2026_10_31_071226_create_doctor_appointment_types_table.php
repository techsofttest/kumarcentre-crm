<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_appointment_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctors')->cascadeOnDelete();
            $table->string('appointment_type', 50);
            $table->unsignedSmallInteger('duration_minutes')->nullable()->comment('Override doctor default; null = use doctor default');
            $table->timestamps();

            $table->unique(['doctor_id', 'appointment_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_appointment_types');
    }
};
