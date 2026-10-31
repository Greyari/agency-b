<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit rows name users (bigint ids) as their subject: sign-ins, sessions, user administration. The
 * column was created as uuid (nullableUuidMorphs), which PostgreSQL refuses for "46" (SQLSTATE 22P02), so
 * every successful sign-in failed after its token was issued. SQLite accepts anything, so the suite never
 * saw it. A string holds a uuid and a bigint alike. PostgreSQL rewrites the table and rebuilds its indexes
 * itself, under one exclusive lock (about 1-2 s per 100k rows, measured locally).
 *
 * Filter activity_log by bound values (where, whereIn, forSubject), never by comparing subject_id with a uuid
 * key column (has, whereHas, whereHasMorph, join): PostgreSQL refuses varchar = uuid, SQLite does not.
 *
 * Laravel's default length (255), not a uuid's 36: SQLite never enforces a varchar length either, so a
 * 36-character limit would bring this exact failure back (green on SQLite, refused by PostgreSQL) for the
 * first subject whose key is longer than a uuid. Passport token ids, for instance, are 80 characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table) {
            $table->string('subject_id')->nullable()->change();
        });
    }

    /** No way back: rows written since may name a user, and "46" is not a uuid. */
    public function down(): void {}
};
