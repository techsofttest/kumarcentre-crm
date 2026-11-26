<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('specialization_id')->constrained('specializations')->restrictOnDelete();
            $table->string('mobile_number', 20);
            $table->string('email')->nullable();
            $table->string('profile_photo')->nullable();
            $table->unsignedSmallInteger('default_appointment_duration')->default(15)->comment('minutes');
            $table->text('public_profile_description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('show_on_public_booking')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index('specialization_id');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctors');
    }
};
