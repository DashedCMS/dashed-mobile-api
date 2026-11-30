<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('dashed__live_activity_tokens')) {
            return;
        }

        // Complete table, including what v4.25.1 added in a separate
        // migration: that one sorts (by name) before this one, so on a fresh
        // install it runs first, finds no table and does nothing.

        Schema::create('dashed__live_activity_tokens', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('activity_type');
            // push_to_start: starts a new activity (one per user, type and
            // environment). update: belongs to one running activity.
            $table->string('kind');
            $table->string('token', 512)->unique();
            $table->string('activity_id')->nullable()->index();
            $table->string('environment');
            // Optional install id from the app: a new push-to-start token of
            // the same device replaces the old one; other devices keep theirs.
            $table->string('device_id')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_pushed_at')->nullable();
            $table->string('last_state_hash')->nullable();
            $table->timestamp('ended_at')->nullable();
            // The device ended the activity itself (swiped away) while the
            // server still had something to show: no restart without an
            // alert until the state has been empty once.
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->index('activity_type', 'dashed_live_activity_tokens_type');
            $table->index(['user_id', 'activity_type', 'kind'], 'dashed_live_activity_tokens_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashed__live_activity_tokens');
    }
};
