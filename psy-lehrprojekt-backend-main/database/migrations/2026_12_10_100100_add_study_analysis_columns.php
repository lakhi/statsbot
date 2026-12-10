<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the analysis needs that cannot be reconstructed after the study.
 *
 * students.stratum      - the stratum the student was allocated in (level x
 *                         prior use), frozen at allocation: the covariates and
 *                         the within-strata permutation test read it directly,
 *                         without the roster key.
 * history.model         - the model version Azure actually answered with
 *                         (response.model), so "one model for the whole window"
 *                         is shown, not assumed.
 * history.latency_ms    - server time from request to answer. The RAG arms
 *                         are slower (retrieval, longer prompts); a side effect
 *                         to report per condition.
 * history.finish_reason - why the model stopped: stop | length (cut off) |
 *                         content_filter (blanked). Turns that "succeed" but
 *                         deliver a damaged answer.
 * turn_error            - turns that failed outright. Before this a failed
 *                         Azure call left no trace at all, so failure rates per
 *                         condition were unknowable. No message text is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->string('stratum')->nullable()->after('allocated_at');
        });

        Schema::table('history', function (Blueprint $table) {
            $table->string('model')->nullable()->after('arm');
            $table->unsignedInteger('latency_ms')->nullable()->after('model');
            $table->string('finish_reason')->nullable()->after('latency_ms');
        });

        Schema::create('turn_error', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_id')->index();
            $table->string('arm')->nullable();
            $table->unsignedBigInteger('started')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error');
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('turn_error');

        Schema::table('history', function (Blueprint $table) {
            $table->dropColumn(['model', 'latency_ms', 'finish_reason']);
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('stratum');
        });
    }
};
