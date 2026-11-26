<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->nullable()
                ->unique()
                ->after('id')
                ->constrained('users')
                ->nullOnDelete();
        });

        // Backfill doctors.user_id from existing doctor users
        $doctorUsers = DB::table('users')->where('role', 'doctor')->get(['id', 'name', 'email']);
        $doctors = DB::table('doctors')->get(['id', 'name', 'email']);

        foreach ($doctors as $doctor) {
            $matchedUserId = null;

            if (! empty($doctor->email)) {
                $exact = $doctorUsers->first(fn ($u) => strcasecmp($u->email, $doctor->email) === 0);
                if ($exact) {
                    $matchedUserId = $exact->id;
                } else {
                    $withoutDr = preg_replace('/^dr\./i', '', $doctor->email);
                    $noPrefix = $doctorUsers->first(fn ($u) => strcasecmp($u->email, $withoutDr) === 0);
                    if ($noPrefix) {
                        $matchedUserId = $noPrefix->id;
                    }
                }
            }

            if ($matchedUserId === null) {
                $cleanName = trim((string) preg_replace('/^dr\.?\s*/i', '', $doctor->name));
                if ($cleanName !== '') {
                    $byName = $doctorUsers->first(fn ($u) => stripos($u->name, $cleanName) !== false);
                    if ($byName) {
                        $matchedUserId = $byName->id;
                    }
                }
            }

            if ($matchedUserId !== null) {
                DB::table('doctors')->where('id', $doctor->id)->update(['user_id' => $matchedUserId]);
            }
        }

        if (Schema::hasColumn('doctors', 'email')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropColumn('email');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('doctors', 'email')) {
            Schema::table('doctors', function (Blueprint $table) {
                $table->string('email')->nullable()->after('specialization_id');
            });
        }

        Schema::table('doctors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
