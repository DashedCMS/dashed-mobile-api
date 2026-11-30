<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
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

        if (! collect(Schema::getIndexes('dashed__live_activity_tokens'))->contains(fn ($i) => $i['name'] === 'dashed_live_activity_tokens_lookup')) {
            Schema::table('dashed__live_activity_tokens', function (Blueprint $table): void {
                $table->index(['user_id', 'activity_type', 'kind'], 'dashed_live_activity_tokens_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::table('dashed__live_activity_tokens', function (Blueprint $table): void {
            $table->dropIndex('dashed_live_activity_tokens_lookup');
            $table->dropColumn(['device_id', 'dismissed_at']);
        });
    }
};
