<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** docs/12: project managers and details, manual task time, and actions by System Admin (no employee record). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $t) {
            $t->text('description')->nullable();
            $t->date('start_on')->nullable();
            $t->date('due_on')->nullable();
        });
        Schema::table('project_members', fn (Blueprint $t) => $t->string('role', 20)->default('member'));
        Schema::table('task_time_entries', function (Blueprint $t) {
            $t->uuid('time_segment_id')->nullable()->change();
            $t->string('source', 10)->default('timer');
            $t->string('note', 500)->nullable();
        });
        Schema::table('tasks', fn (Blueprint $t) => $t->uuid('reporter_id')->nullable()->change());
        Schema::table('task_comments', fn (Blueprint $t) => $t->uuid('author_id')->nullable()->change());
        Schema::table('task_activity', function (Blueprint $t) {
            $t->uuid('actor_id')->nullable()->change();
            // Two 200-character titles plus the sentence around them do not fit in 255.
            $t->string('text', 600)->change();
        });
    }

    /** Nullable columns stay nullable: rows by System Admin would not fit the old schema. Manual time is kept too. */
    public function down(): void
    {
        Schema::table('task_time_entries', fn (Blueprint $t) => $t->dropColumn(['source', 'note']));
        Schema::table('project_members', fn (Blueprint $t) => $t->dropColumn('role'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['description', 'start_on', 'due_on']));
    }
};
