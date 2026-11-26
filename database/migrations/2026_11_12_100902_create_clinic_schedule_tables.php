<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Clinic Working Days (7 days of week: 0=Sunday, 1=Monday, ..., 6=Saturday)
        Schema::create('clinic_working_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('day_of_week')->unique()->comment('0=Sunday, 1=Monday, ..., 6=Saturday');
            $table->boolean('is_working')->default(true);
            $table->timestamps();
        });

        // 2. Clinic Working Sessions (multiple per day)
        Schema::create('clinic_working_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_working_day_id')->constrained('clinic_working_days')->cascadeOnDelete();
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['clinic_working_day_id', 'sort_order']);
        });

        // 3. Common Breaks (within working sessions)
        Schema::create('clinic_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_working_session_id')->constrained('clinic_working_sessions')->cascadeOnDelete();
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();

            $table->index('clinic_working_session_id');
        });

        // 4. Doctor & Clinic Schedule Exclusions
        Schema::create('doctor_schedule_exclusions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->nullable()->constrained('doctors')->cascadeOnDelete()->comment('NULL = all doctors (clinic-wide)');
            $table->date('exclusion_date');
            $table->time('start_time')->nullable()->comment('NULL = full day exclusion');
            $table->time('end_time')->nullable()->comment('NULL = full day exclusion');
            $table->string('reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['doctor_id', 'exclusion_date']);
            $table->index('exclusion_date');
        });

        // Seed initial clinic working days & default working sessions (Monday-Saturday 09:00 - 17:00 with lunch break 13:00 - 14:00)
        $now = now();
        $days = [
            0 => false, // Sunday closed by default
            1 => true,  // Monday
            2 => true,  // Tuesday
            3 => true,  // Wednesday
            4 => true,  // Thursday
            5 => true,  // Friday
            6 => true,  // Saturday
        ];

        foreach ($days as $day => $isWorking) {
            $dayId = DB::table('clinic_working_days')->insertGetId([
                'day_of_week' => $day,
                'is_working' => $isWorking,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($isWorking) {
                $sessionId = DB::table('clinic_working_sessions')->insertGetId([
                    'clinic_working_day_id' => $dayId,
                    'start_time' => '09:00:00',
                    'end_time' => '17:00:00',
                    'sort_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('clinic_breaks')->insert([
                    'clinic_working_session_id' => $sessionId,
                    'start_time' => '13:00:00',
                    'end_time' => '14:00:00',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_schedule_exclusions');
        Schema::dropIfExists('clinic_breaks');
        Schema::dropIfExists('clinic_working_sessions');
        Schema::dropIfExists('clinic_working_days');
    }
};
