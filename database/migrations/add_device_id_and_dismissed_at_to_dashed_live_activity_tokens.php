<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    /**
     * For databases created by v4.25.0. Sorts before the create migration, so
     * on a fresh install it finds no table and returns; the create migration
     * then builds the complete table. Every step is guarded (idempotent).
     */
    public function up(): void
    {
        if (! Schema::hasTable('dashed__live_activity_tokens')) {
            return;
        }

        Schema::table('dashed__live_activity_tokens', function (Blueprint $table): void {
            if (! Schema::hasColumn('dashed__live_activity_tokens', 'device_id')) {
                // Optional install id from the app: a new push-to-start token of
                // the same device replaces the old one; other devices keep theirs.
                $table->string('device_id')->nullable()->after('environment');
            }
            if (! Schema::hasColumn('dashed__live_activity_tokens', 'dismissed_at')) {
                // The device ended the activity itself (swiped away) while the
                // server still had something to show: no restart without an
                // alert until the state has been empty once.
                $table->timestamp('dismissed_at')->nullable()->after('ended_at');
            }
        });

        $indexes = collect(Schema::getIndexes('dashed__live_activity_tokens'))->pluck('name');

        Schema::table('dashed__live_activity_tokens', function (Blueprint $table) use ($indexes): void {
            if (! $indexes->contains('dashed_live_activity_tokens_lookup')) {
                $table->index(['user_id', 'activity_type', 'kind'], 'dashed_live_activity_tokens_lookup');
            }
            if (! $indexes->contains('dashed_live_activity_tokens_type')) {
                $table->index('activity_type', 'dashed_live_activity_tokens_type');
            }
        });
    }

    public function down(): void
    {
        // The create migration owns these columns since v4.25.2 (fresh
        // installs get them there); dropping the table removes them.
    }
};
