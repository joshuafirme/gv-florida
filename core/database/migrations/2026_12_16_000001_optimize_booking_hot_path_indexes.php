<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'booked_tickets' => ['booking_history_user_id_index', ['user_id', 'id']],
        'trips' => ['trip_origin_status_index', ['start_from', 'status']],
        'ticket_prices' => ['ticket_price_route_fleet_index', ['vehicle_route_id', 'fleet_type_id']],
        'ticket_price_by_stoppages' => ['ticket_stoppage_price_index', ['ticket_price_id']],
        'frontends' => ['frontend_content_lookup_index', ['data_keys', 'tempname', 'id']],
        'deposits' => ['deposit_provider_reference_index', ['pay_reference']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => [$name, $columns]) {
            if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns)) {
                continue;
            }

            foreach (Schema::getIndexes($table) as $index) {
                if ($index['name'] === $name || array_slice($index['columns'], 0, count($columns)) === $columns) {
                    continue 2;
                }
            }

            if (DB::getDriverName() === 'mysql') {
                $columnList = implode(', ', array_map(fn ($column) => "`{$column}`", $columns));
                $this->runOnlineDdl("ALTER TABLE `{$table}` ADD INDEX `{$name}` ({$columnList}), ALGORITHM=INPLACE, LOCK=NONE");
            } else {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES) as $table => [$name]) {
            if (!Schema::hasTable($table) || !Schema::hasIndex($table, $name)) {
                continue;
            }

            if (DB::getDriverName() === 'mysql') {
                $this->runOnlineDdl("ALTER TABLE `{$table}` DROP INDEX `{$name}`, ALGORITHM=INPLACE, LOCK=NONE");
            } else {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }

    private function runOnlineDdl(string $statement): void
    {
        $originalTimeout = (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS lock_wait_timeout')->lock_wait_timeout;
        DB::statement('SET SESSION lock_wait_timeout = 15');

        try {
            DB::statement($statement);
        } finally {
            DB::statement("SET SESSION lock_wait_timeout = {$originalTimeout}");
        }
    }
};
