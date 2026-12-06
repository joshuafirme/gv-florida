<?php

namespace Tests\Unit;

use App\Models\BookedTicket;
use App\Models\Counter;
use App\Models\Deposit;
use App\Models\FleetType;
use App\Models\Gateway;
use App\Models\Schedule;
use App\Models\Trip;
use Tests\TestCase;

class PerTicketPaymentFeeTest extends TestCase
{
    public function test_three_tickets_are_charged_three_fixed_fees_for_cash_and_paynamics(): void
    {
        foreach ([1001, 126] as $methodCode) {
            $payment = new Deposit;
            $payment->method_code = $methodCode;
            $payment->applyPerTicketFees(50, 0, 6900, 3);

            $this->assertSame(150.0, (float) $payment->charge);
            $this->assertSame('3 tickets x 50.00 = 150.00', $payment->paymentFeeComputation());
            $this->assertSame(3, $payment->fee_breakdown['ticket_count']);
        }
    }

    public function test_percentage_charge_is_applied_once_to_the_fare_subtotal(): void
    {
        $payment = new Deposit;
        $payment->applyPerTicketFees(50, 2, 6000, 3);

        $this->assertSame(270.0, (float) $payment->charge);
        $this->assertSame('3 tickets x 50.00 = 150.00; 2% x 6,000.00 = 120.00', $payment->paymentFeeComputation());
    }

    public function test_single_ticket_and_zero_fee_calculations(): void
    {
        $payment = new Deposit;
        $payment->applyPerTicketFees(50, 0, 2300, 1);
        $this->assertSame(50.0, (float) $payment->charge);
        $this->assertSame('1 ticket x 50.00 = 50.00', $payment->paymentFeeComputation());
        $payment->applyPerTicketFees(0, 0, 6900, 3);
        $this->assertSame(0.0, (float) $payment->charge);
        $this->assertSame('', $payment->paymentFeeComputation());
    }

    public function test_breakdown_remains_visible_when_the_charge_is_rounded_to_cents(): void
    {
        $payment = new Deposit;
        $payment->applyPerTicketFees(50, 2.5, 1899, 3);
        $payment->charge = round((float) $payment->charge, 2);
        $this->assertSame('3 tickets x 50.00 = 150.00; 2.5% x 1,899.00 = 47.48', $payment->paymentFeeComputation());
    }

    public function test_legacy_payments_are_not_repriced_or_given_an_inferred_breakdown(): void
    {
        $payment = new Deposit;
        $payment->forceFill(['charge' => 50, 'final_amount' => 6950]);
        $before = $payment->getAttributes();
        $this->assertSame('', $payment->paymentFeeComputation());
        $this->assertSame($before, $payment->getAttributes());
        $this->assertSame('', trim(view('partials.payment-fee-computation', ['deposit' => $payment])->render()));
    }

    public function test_saved_breakdown_is_used_and_stale_breakdowns_are_hidden(): void
    {
        $payment = new Deposit;
        $payment->applyPerTicketFees(50, 0, 6900, 3);
        $this->assertStringContainsString('3 tickets x 50.00 = 150.00', view('partials.payment-fee-computation', ['deposit' => $payment])->render());
        $payment->charge = 200;
        $this->assertSame('', $payment->paymentFeeComputation());
    }

    public function test_empty_bookings_cannot_create_a_per_ticket_fee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Deposit)->applyPerTicketFees(50, 0, 0, 0);
    }

    public function test_three_passenger_voucher_includes_the_fee_computation_and_fits_one_printed_page(): void
    {
        $payment = new Deposit;
        $payment->forceFill(['amount' => 6900, 'final_amount' => 7050, 'status' => 1, 'completed_at' => now()]);
        $payment->applyPerTicketFees(50, 0, 6900, 3);
        $payment->setRelation('userDiscount', null);
        $payment->setRelation('gateway', (new Gateway)->forceFill(['name' => 'Paynamics']));
        $trip = new Trip;
        $trip->setRelation('schedule', (new Schedule)->forceFill(['start_from' => '18:00:00']));
        $trip->setRelation('fleetType', (new FleetType)->forceFill(['name' => 'Executive Sleeper']));
        $ticket = (new BookedTicket)->forceFill([
            'id' => 1, 'pnr_number' => 'FEE-TEST-ONLY', 'sub_total' => 6900,
            'date_of_journey' => now()->addWeek()->toDateString(), 'seats' => ['D1', 'D2', 'D3'],
            'passenger_manifest' => array_map(fn ($number) => [
                'seat' => 'D'.$number, 'name' => 'Test Passenger '.$number, 'passenger_type' => 'regular', 'fare' => 2300,
            ], range(1, 3)),
        ]);
        $ticket->setRelation('deposit', $payment);
        $ticket->setRelation('user', null);
        $ticket->setRelation('trip', $trip);
        $ticket->setRelation('pickup', (new Counter)->forceFill(['name' => 'SAMPALOC', 'city' => 'METRO MANILA']));
        $ticket->setRelation('drop', (new Counter)->forceFill(['name' => 'TUGUEGARAO', 'city' => 'CAGAYAN']));
        $html = view('templates.basic.user.print_ticket_online', ['ticket' => $ticket, 'renderForPdf' => true])->render();
        $this->assertStringContainsString('3 tickets x 50.00 = 150.00', $html);
        $this->assertStringContainsString('PHP 7,050.00', $html);
        $controller = app(\App\Http\Controllers\User\UserController::class);
        $options = (new \ReflectionMethod($controller, 'ticketPdfOptions'))->invoke($controller);
        $pdf = app('dompdf.wrapper')->setOptions($options, true)->loadHTML($html)->setPaper('A4', 'portrait');
        (new \ReflectionMethod($controller, 'registerOnlineTicketFonts'))->invoke($controller, $pdf);
        $bytes = $pdf->output();
        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
        if (getenv('GVF_FEE_PDF_CHECK')) {
            file_put_contents(sys_get_temp_dir().'/gvf-per-ticket-fee-voucher.pdf', $bytes);
        }
    }
}
