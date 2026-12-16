<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BookingHotPathIndexesTest extends TestCase
{
    private const COLUMNS = [
        'booked_tickets' => ['user_id', 'id'],
        'trips' => ['start_from', 'status'],
        'ticket_prices' => ['vehicle_route_id', 'fleet_type_id'],
        'ticket_price_by_stoppages' => ['ticket_price_id'],
        'frontends' => ['data_keys', 'tempname', 'id'],
        'deposits' => ['pay_reference'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::COLUMNS as $table => $columns) {
            Schema::create($table, function (Blueprint $blueprint) use ($columns) {
                $blueprint->id();
                foreach (array_diff($columns, ['id']) as $column) {
                    $blueprint->string($column)->nullable();
                }
            });
        }
    }

    public function test_indexes_are_idempotent_and_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_16_000001_optimize_booking_hot_path_indexes.php');
        $migration->up();
        $migration->up();
        foreach (self::COLUMNS as $table => $columns) {
            $matching = collect(Schema::getIndexes($table))->where('columns', $columns);
            $this->assertCount(1, $matching, $table);
        }
        $migration->down();
        foreach (self::COLUMNS as $table => $columns) {
            $this->assertFalse(Schema::hasIndex($table, $columns));
        }
    }

    public function test_existing_covering_indexes_are_not_duplicated_or_removed(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->string('provider');
            $table->index(['pay_reference', 'provider'], 'existing_provider_lookup');
        });
        $migration = require database_path('migrations/2026_12_16_000001_optimize_booking_hot_path_indexes.php');
        $migration->up();
        $this->assertFalse(Schema::hasIndex('deposits', 'deposit_provider_reference_index'));
        $migration->down();
        $this->assertTrue(Schema::hasIndex('deposits', 'existing_provider_lookup'));
    }
}
