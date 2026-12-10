<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The roster is keyed by HMAC-SHA256(uid) instead of the uid itself.
 *
 * The study roster lists every enrolled psychology student, most of whom will
 * never open StatsBot. Storing their u:account IDs on the pod would put a
 * readable list of ~3,500 students on a server that only needs to answer "is
 * this student on the list, and at which level?". The hash answers that for
 * anyone who logs in and for no one else (see App\Support\RosterHash).
 *
 * Drop + recreate rather than alter: before this migration the table only ever
 * held test-phase rows (study:roster), which are re-pointed by hand anyway, and
 * changing a primary key in place differs between MariaDB and SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('roster');

        Schema::create('roster', function (Blueprint $table) {
            $table->string('uid_hash', 64)->primary();
            $table->string('status');      // bachelor | master
            $table->string('provenance');  // e.g. enrolment-2026-12-09, test-phase
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roster');

        Schema::create('roster', function (Blueprint $table) {
            $table->string('uid')->primary();
            $table->string('status');
            $table->string('provenance');
            $table->timestamps();
        });
    }
};
