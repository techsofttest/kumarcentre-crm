<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctor_schedule_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_schedule_id')->constrained('doctor_schedules')->cascadeOnDelete();
            $table->time('break_start');
            $table->time('break_end');
            $table->timestamps();

            $table->index('doctor_schedule_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_schedule_breaks');
    }
};
