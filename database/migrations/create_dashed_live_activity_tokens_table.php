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
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_pushed_at')->nullable();
            $table->string('last_state_hash')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashed__live_activity_tokens');
    }
};
