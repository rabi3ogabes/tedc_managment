<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «إشعارات الاعتماد»: who was told when a group's people were approved — each trainee whose place was approved, each
 * trainer given the group, and the supervisor who is then told that they were approved and told. A row is kept for
 * somebody who could NOT be told as well (no account, the notice switched off), so the administrator sees who did not
 * get it and why. `digest_id` ties a trainee's or a trainer's row to the supervisor's notice that reported it; a row
 * without one has not been reported to the supervisor yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('group_id')->constrained('training_groups')->cascadeOnDelete();
            $table->string('role', 16);            // trainee | trainer | supervisor
            $table->string('subject_key', 64);     // the registration, the trainer, or the notice's own id for a supervisor
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name_ar')->nullable();   // the name as it was: a trainer without an account has no user to read it from
            $table->string('name_en')->nullable();
            $table->uuid('notification_id')->nullable()->index();   // the notification that was written, when one was
            $table->string('outcome', 24);         // notified | no_account | switched_off
            $table->uuid('digest_id')->nullable();
            $table->json('meta')->nullable();      // a supervisor's notice: how many trainers and trainees it reports
            $table->timestamps();
            $table->unique(['group_id', 'role', 'subject_key']);
            $table->index(['program_id', 'created_at']);
            $table->index(['group_id', 'digest_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_notices');
    }
};
