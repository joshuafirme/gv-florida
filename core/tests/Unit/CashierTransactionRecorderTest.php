<?php

namespace Tests\Unit;

use App\Models\Admin;
use App\Models\BookedTicket;
use App\Models\CashierTransactionEvent;
use App\Models\Deposit;
use App\Models\OnlineTicketValidation;
use App\Models\SlipSeriesNumber;
use App\Models\Trip;
use App\Models\Schedule;
use App\Models\FleetType;
use App\Models\VehicleRoute;
use App\Models\Counter;
use App\Services\CashierTransactionRecorder;
use App\Services\TicketPassengerResolver;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class CashierTransactionRecorderTest extends TestCase
{
    private Capsule $database;

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = new Capsule();
        $this->database->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $this->database->setAsGlobal();
        $this->database->bootEloquent();

        $this->database->schema()->create('cashier_transaction_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('admin_id');
            $table->unsignedBigInteger('booked_ticket_id')->nullable();
            $table->unsignedBigInteger('slip_series_number_id')->nullable();
            $table->unsignedBigInteger('deposit_id')->nullable();
            $table->string('event_key')->unique();
            $table->string('status');
            $table->timestamp('processed_at');
            $table->string('source')->nullable();
            $table->string('pnr')->nullable();
            $table->string('reference_no')->nullable();
            $table->string('passenger_name')->nullable();
            $table->string('passenger_type')->nullable();
            $table->string('passenger_id')->nullable();
            $table->date('journey_date')->nullable();
            $table->time('departure_time')->nullable();
            $table->string('trip_class')->nullable();
            $table->string('trip_route')->nullable();
            $table->string('seat_no')->nullable();
            $table->string('drop_off')->nullable();
            $table->string('km_post')->nullable();
            $table->string('payment_method')->nullable();
            $table->decimal('base_fare', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('surcharge_amount', 14, 2)->default(0);
            $table->decimal('amount', 14, 2)->default(0);
            $table->text('reason')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamps();
        });

        $this->database->schema()->create('online_ticket_validations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('slip_series_number_id');
            $table->unsignedBigInteger('booked_ticket_id');
            $table->unsignedBigInteger('deposit_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        parent::tearDown();
    }

    public function test_sold_snapshot_is_not_overwritten_after_rebooking(): void
    {
        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $store = new ReflectionMethod($recorder, 'store');
        $original = $this->snapshot('2026-07-31', '1-D1', 'Laoag');
        $rebooked = $this->snapshot('2026-08-02', '1-D1', 'Laoag');

        $store->invoke(
            $recorder,
            'sold:10:100677',
            1,
            'Sold',
            $original,
            2100,
            null,
            Carbon::parse('2026-07-27 16:52:00')
        );
        $store->invoke(
            $recorder,
            'sold:10:100677',
            1,
            'Sold',
            $rebooked,
            2100,
            null,
            Carbon::parse('2026-07-27 16:52:00')
        );
        $store->invoke(
            $recorder,
            'rebooked:batch:100677',
            1,
            'Rebooked',
            $rebooked,
            0,
            'Travel date changed from 2026-07-31 to 2026-08-02',
            Carbon::parse('2026-07-27 16:53:00')
        );

        $sold = CashierTransactionEvent::where('status', 'Sold')->firstOrFail();
        $rebooking = CashierTransactionEvent::where('status', 'Rebooked')->firstOrFail();

        $this->assertSame('2026-07-31', $sold->journey_date->format('Y-m-d'));
        $this->assertSame('1-D1', $sold->seat_no);
        $this->assertSame(2100.0, (float) $sold->amount);
        $this->assertSame('2026-08-02', $rebooking->journey_date->format('Y-m-d'));
        $this->assertSame(0.0, (float) $rebooking->amount);
        $this->assertSame(2, CashierTransactionEvent::count());
    }

    public function test_legacy_overwritten_sold_date_is_restored_from_first_rebooking(): void
    {
        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $store = new ReflectionMethod($recorder, 'store');
        $rebooked = $this->snapshot('2026-08-02', '1-D1', 'Laoag');

        $sold = $store->invoke(
            $recorder,
            'sold:10:100677',
            1,
            'Sold',
            $rebooked,
            2100,
            null,
            Carbon::parse('2026-07-27 16:52:00')
        );
        $store->invoke(
            $recorder,
            'rebooked:batch:100677',
            1,
            'Rebooked',
            $rebooked,
            0,
            'Travel date changed from 2026-07-31 to 2026-08-02',
            Carbon::parse('2026-07-27 16:53:00')
        );

        $restore = new ReflectionMethod($recorder, 'restoreOriginalSoldTravelDetails');
        $restore->invoke($recorder, $sold);
        $sold->refresh();

        $this->assertSame('2026-07-31', $sold->journey_date->format('Y-m-d'));
        $this->assertSame('1-D1', $sold->seat_no);
        $this->assertSame(2100.0, (float) $sold->amount);
    }

    public function test_authorization_snapshot_records_authorizer_time_and_optional_remarks(): void
    {
        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $method = new ReflectionMethod($recorder, 'withAuthorizationAudit');
        $authorizer = (new Admin())->forceFill(['id' => 17, 'name' => 'Authorized Supervisor']);
        $cashier = (new Admin())->forceFill(['id' => 9, 'name' => 'Counter Cashier']);

        $snapshot = $method->invoke(
            $recorder,
            [],
            $authorizer,
            $cashier,
            'Ticket Rebooking',
            Carbon::parse('2026-08-14 14:35:10', 'Asia/Manila'),
            'Approved as an operational correction.'
        );

        $authorization = $snapshot['authorization'];

        $this->assertSame('Authorized Supervisor', $authorization['authorized_by_name']);
        $this->assertSame(17, $authorization['authorization_code_owner_id']);
        $this->assertSame('Counter Cashier', $authorization['performed_by_name']);
        $this->assertSame('2026-08-14T14:35:10+08:00', $authorization['authorized_at']);
        $this->assertSame('Approved as an operational correction.', $authorization['approval_remarks']);
    }

    public function test_transfer_history_sequence_has_no_one_transfer_limit(): void
    {
        $this->database->table('cashier_transaction_events')->insert([
            'admin_id' => 1,
            'slip_series_number_id' => 100677,
            'event_key' => 'transferred:first:100677',
            'status' => 'Transferred',
            'processed_at' => '2026-10-14 09:00:00',
            'amount' => 0,
            'created_at' => '2026-10-14 09:00:00',
            'updated_at' => '2026-10-14 09:00:00',
        ]);
        $slip = (new SlipSeriesNumber())->forceFill(['id' => 100677]);
        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $method = new ReflectionMethod($recorder, 'withTransferHistory');

        $snapshot = $method->invoke($recorder, [], ['status' => 'Upgraded'], $slip);

        $this->assertSame(2, $snapshot['transfer']['sequence']);
        $this->assertSame(2, $snapshot['transfer_sequence']);
    }

    public function test_seat_change_history_has_an_independent_sequence_and_keeps_both_seats(): void
    {
        $this->database->table('cashier_transaction_events')->insert([
            'admin_id' => 1,
            'slip_series_number_id' => 100677,
            'event_key' => 'seat-changed:first:100677',
            'status' => CashierTransactionEvent::STATUS_SEAT_CHANGED,
            'processed_at' => '2026-10-14 09:00:00',
            'amount' => 0,
            'created_at' => '2026-10-14 09:00:00',
            'updated_at' => '2026-10-14 09:00:00',
        ]);
        $slip = (new SlipSeriesNumber())->forceFill(['id' => 100677, 'seat' => '1-D2']);
        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $method = new ReflectionMethod($recorder, 'withRebookingHistory');

        $snapshot = $method->invoke($recorder, [], [
            'previous' => ['seats_by_reference' => ['100677' => '1-D1']],
            'new' => ['seats_by_reference' => ['100677' => '1-D2']],
        ], $slip, 0, CashierTransactionEvent::STATUS_SEAT_CHANGED);

        $this->assertSame(CashierTransactionEvent::STATUS_SEAT_CHANGED, $snapshot['rebooking']['action_status']);
        $this->assertSame(2, $snapshot['rebooking']['sequence']);
        $this->assertSame('1-D1', $snapshot['rebooking']['previous_seat']);
        $this->assertSame('1-D2', $snapshot['rebooking']['new_seat']);
    }

    public function test_online_validation_uses_the_slips_current_ticket_after_rebooking(): void
    {
        $this->database->table('online_ticket_validations')->insert([
            'id' => 50,
            'slip_series_number_id' => 100677,
            'booked_ticket_id' => 20,
            'deposit_id' => 10,
            'created_at' => '2026-09-15 09:00:00',
            'updated_at' => '2026-09-15 09:00:00',
        ]);

        $oldTicket = (new BookedTicket())->forceFill([
            'id' => 20,
            'date_of_journey' => '2026-09-15',
        ]);
        $currentTicket = (new BookedTicket())->forceFill([
            'id' => 21,
            'date_of_journey' => '2026-10-13',
        ]);
        $currentTicket->setRelation('deposit', (new Deposit())->forceFill(['id' => 11]));
        $slip = (new SlipSeriesNumber())->forceFill([
            'id' => 100677,
            'booked_ticket_id' => 21,
        ]);
        $slip->setRelation('bookedTicket', $currentTicket);

        $validation = OnlineTicketValidation::findOrFail(50);
        $validation->setRelation('bookedTicket', $oldTicket);
        $validation->setRelation('slipSeriesNumber', $slip);

        $recorder = new CashierTransactionRecorder(new TicketPassengerResolver());
        $synchronize = new ReflectionMethod($recorder, 'synchronizeOnlineValidationTicket');
        $resolvedTicket = $synchronize->invoke($recorder, $validation);

        $this->assertSame(21, $resolvedTicket->id);
        $this->assertSame('2026-10-13', $resolvedTicket->date_of_journey);
        $this->assertSame(21, (int) $validation->booked_ticket_id);
        $this->assertSame(11, (int) $validation->deposit_id);
        $this->assertSame(21, (int) OnlineTicketValidation::findOrFail(50)->booked_ticket_id);
    }

    public function test_rebuilding_a_sale_after_validation_does_not_deduct_the_discount_twice(): void
    {
        $ticket = (new BookedTicket())->forceFill([
            'id' => 20, 'unit_price' => 755, 'sub_total' => 605,
            'pickup_point' => 1, 'dropping_point' => 2,
            'date_of_journey' => '2026-12-02',
            'passenger_manifest' => [[
                'seat' => '1-D1', 'name' => 'Verified Passenger', 'passenger_type' => 'discounted',
                'discount_name' => 'Senior Citizen', 'base_fare' => 755, 'discount_amount' => 150,
                'fare' => 605, 'contact_number' => '09171234567',
                'online_validation_id' => 10, 'validation_original_fare' => 755,
            ]],
        ]);
        $route = new VehicleRoute(['name' => 'Test Route', 'route_stops' => [
            ['counter_id' => 1, 'km_post' => 0], ['counter_id' => 2, 'km_post' => 100],
        ]]);
        $trip = (new Trip())->setRelation('route', $route)
            ->setRelation('schedule', new Schedule(['start_from' => '17:00:00']))
            ->setRelation('fleetType', new FleetType(['name' => 'Test Bus']));
        $ticket->setRelation('trip', $trip);
        $ticket->setRelation('pickup', new Counter(['name' => 'Origin']));
        $ticket->setRelation('drop', new Counter(['name' => 'Destination']));
        foreach (['user', 'deposit', 'paymentSourceDeposit'] as $relation) {
            $ticket->setRelation($relation, null);
        }
        $slip = (new SlipSeriesNumber())->forceFill(['id' => 100677, 'seat' => '1-D1']);
        $ticket->setRelation('slipSeriesNumbers', new \Illuminate\Database\Eloquent\Collection([$slip]));
        $deposit = (new Deposit())->forceFill([
            'id' => 10, 'status' => 1, 'processed_by_admin_id' => 1, 'completed_at' => '2026-12-01 09:00:00',
        ]);
        $deposit->setRelation('bookedTicket', $ticket);

        (new CashierTransactionRecorder(new TicketPassengerResolver()))->recordSold($deposit);

        $sale = CashierTransactionEvent::where('event_key', 'sold:10:100677')->firstOrFail();
        $this->assertSame(755.0, (float) $sale->amount);
        $this->assertSame(0.0, (float) $sale->discount_amount);
        $this->assertSame(755.0, (float) $sale->snapshot['fare']);
        $this->assertSame(605, $ticket->passenger_manifest[0]['fare']);
    }

    private function snapshot(string $date, string $seat, string $route): array
    {
        return [
            'booked_ticket_id' => 20,
            'slip_series_number_id' => 100677,
            'deposit_id' => 10,
            'source' => 'Kiosk',
            'pnr' => 'TESTPNR',
            'reference_no' => '100677',
            'passenger_name' => 'Guest',
            'passenger_type' => 'Regular',
            'journey_date' => $date,
            'departure_time' => '21:05:00',
            'trip_class' => 'Executive Sleeper',
            'trip_route' => $route,
            'seat_no' => $seat,
            'drop_off' => 'Laoag',
            'km_post' => 'KM 488',
            'payment_method' => 'Cash',
            'base_fare' => 2100,
            'discount_amount' => 0,
            'surcharge_amount' => 0,
            'fare' => 2100,
        ];
    }
}
