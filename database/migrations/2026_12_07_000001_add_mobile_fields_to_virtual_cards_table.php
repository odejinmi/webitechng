<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('virtual_cards')) {
            return;
        }

        $hasName = Schema::hasColumn('virtual_cards', 'name_on_card');
        $hasBalance = Schema::hasColumn('virtual_cards', 'balance');
        $hasLastSyncedAt = Schema::hasColumn('virtual_cards', 'last_synced_at');

        Schema::table('virtual_cards', function (Blueprint $table) use ($hasName, $hasBalance, $hasLastSyncedAt) {
            if (!$hasName) {
                $table->string('name_on_card')->nullable()->after('card_id');
            }
            if (!$hasBalance) {
                $table->decimal('balance', 28, 8)->default(0)->after('currency');
            }
            if (!$hasLastSyncedAt) {
                $table->timestamp('last_synced_at')->nullable()->after('api');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('virtual_cards')) {
            return;
        }

        $columns = collect(['name_on_card', 'balance', 'last_synced_at'])
            ->filter(fn (string $column) => Schema::hasColumn('virtual_cards', $column))
            ->values()
            ->all();

        if ($columns) {
            Schema::table('virtual_cards', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
