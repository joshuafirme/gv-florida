<?php

namespace Tests\Unit;

use App\Models\FleetType;
use App\Services\SeatLayoutService;
use Dompdf\Canvas;
use Dompdf\Frame;
use Tests\TestCase;

class ManifestPrintLayoutTest extends TestCase
{
    public function test_vacant_superdeluxe_rear_seats_keep_the_full_row_height(): void
    {
        [$pdf, $frames, $data] = $this->renderManifest($this->superdeluxeFleet());

        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $seats = collect($frames['manifest-seat']);
        $this->assertCount(29, $seats->where('label', '!=', 'CR'));

        foreach (['26', '27', '28', '29'] as $label) {
            $seat = $seats->firstWhere('label', $label);
            $this->assertNotNull($seat, "Rear seat {$label} is missing.");
            $this->assertGreaterThanOrEqual(
                ($data['manifestPrint']['row_height_mm'] - 2) * 72 / 25.4,
                $seat['box']['h'],
                "Vacant rear seat {$label} collapsed."
            );
        }
    }

    public function test_print_preserves_online_pending_locked_and_unavailable_colors(): void
    {
        [$pdf, $frames] = $this->renderManifest($this->superdeluxeFleet(), true);

        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $this->assertColor('#eef9ff', $frames['online-booking'][0]['background']);
        $this->assertColor('#168bb6', $frames['manifest-seat-status'][0]['color']);
        $this->assertColor('#fff0f4', $frames['pending-payment'][0]['background']);
        $this->assertColor('#fff8e8', $frames['admin-locked'][0]['background']);
        $this->assertColor('#f2f3f5', $frames['disabled'][0]['background']);
        $this->assertColor('#eef3f7', $frames['comfort-room'][0]['background']);
    }

    public function test_print_uses_readable_reference_km_and_blocking_text_with_a_bottom_footer(): void
    {
        [, $frames] = $this->renderManifest($this->superdeluxeFleet(), true);

        $this->assertGreaterThanOrEqual(10.5, $frames['manifest-reference'][0]['font_size']);
        $this->assertGreaterThanOrEqual(9, $frames['manifest-km-post'][0]['font_size']);
        $this->assertGreaterThanOrEqual(7.5, $frames['manifest-passenger-name'][0]['font_size']);
        $this->assertGreaterThanOrEqual(7.5, $frames['manifest-lock-reason'][0]['font_size']);
        $this->assertGreaterThanOrEqual(7.5, $frames['manifest-lock-verifier'][0]['font_size']);

        $seat = $frames['admin-locked'][0]['box'];
        $footer = $frames['manifest-lock-details'][0]['box'];
        $label = $frames['manifest-lock-label'][0]['box'];
        $reason = $frames['manifest-lock-reason'][0]['box'];
        $this->assertLessThan($seat['y'] + $seat['h'], $footer['y'] + $footer['h'] + 1);
        $this->assertGreaterThan($seat['y'] + $seat['h'] / 2, $footer['y'] + $footer['h']);
        $this->assertGreaterThan($reason['y'], $label['y']);
        $this->assertSame('right', $frames['manifest-lock-label'][0]['text_align']);
        $this->assertSeatContentsFit($frames);
    }

    public function test_fully_booked_two_deck_layout_stays_on_one_legal_page(): void
    {
        $fleet = new FleetType([
            'name' => 'Executive Sleeper', 'seat_layout' => '2x1',
            'deck_seats' => [18, 16], 'last_row' => [0, 4], 'prefixes' => ['D', 'U'],
            'cr_position' => 'Right', 'cr_row' => 3, 'cr_row_covered' => 1,
            'cr_column_covered' => 1, 'cr_override_seat' => true,
        ]);
        [$pdf, $frames, $data] = $this->renderManifest($fleet, true, true);

        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $this->assertCount(count($data['manifestLayout']['seat_ids']) + 1, $frames['manifest-seat']);
        $this->assertCount(2, $frames['manifest-deck-title']);
        $this->assertGreaterThanOrEqual(9, $frames['manifest-reference'][0]['font_size']);
        $this->assertSeatContentsFit($frames);
    }

    public function test_legacy_manifest_aisles_do_not_take_up_an_entire_seat_column(): void
    {
        [, $frames] = $this->renderManifest($this->superdeluxeFleet());

        $this->assertGreaterThan(3 * $frames['manifest-aisle'][0]['box']['w'], $frames['manifest-seat'][0]['box']['w']);
    }

    public function test_regular_sleeper_with_two_aisles_and_upper_deck_locks_stays_readable_on_one_page(): void
    {
        $fleet = new FleetType([
            'name' => 'Regular Sleeper', 'seat_layout' => '1x1x1',
            'deck_seats' => [18, 18], 'last_row' => [0, 0], 'prefixes' => ['D', 'U'],
            'cr_position' => 'Right', 'cr_row' => 3, 'cr_row_covered' => 1,
            'cr_column_covered' => 1, 'cr_override_seat' => true,
        ]);
        [$pdf, $frames] = $this->renderManifest($fleet, true, true, ['U1', 'U2']);

        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $this->assertCount(36, $frames['manifest-seat']);
        $this->assertSame(['U1', 'U2'], array_column($frames['admin-locked'], 'label'));
        $this->assertGreaterThan(3 * $frames['manifest-aisle'][0]['box']['w'], $frames['manifest-seat'][0]['box']['w']);
        $this->assertGreaterThanOrEqual(10.5, $frames['manifest-reference'][0]['font_size']);
        $this->assertGreaterThanOrEqual(9, $frames['manifest-km-post'][0]['font_size']);
        $this->assertGreaterThanOrEqual(7.5, $frames['manifest-lock-reason'][0]['font_size']);
        $this->assertSeatContentsFit($frames);
    }

    public function test_large_fleets_continue_without_blank_pages_or_clipped_passenger_details(): void
    {
        $fleet = new FleetType([
            'name' => 'Super Bus', 'seat_layout' => '2x2', 'deck_seats' => [65],
            'last_row' => [5], 'prefixes' => [''],
        ]);
        [$pdf, $frames] = $this->renderManifest($fleet, true, true);

        $this->assertSame(2, $pdf->getCanvas()->get_page_count());
        $this->assertCount(65, $frames['manifest-seat']);
        $this->assertSame(1, $frames['manifest-seat'][0]['page']);
        $this->assertSame(2, collect($frames['manifest-seat'])->firstWhere('label', '65')['page']);
        $this->assertCount(2, $frames['manifest-deck-title']);
        $this->assertSeatContentsFit($frames);
    }

    public function test_custom_numbering_rear_seats_and_spanning_comfort_rooms_are_preserved(): void
    {
        $fleet = new FleetType([
            'name' => 'Custom Superdeluxe', 'seat_layout' => '2x1', 'deck_seats' => [11],
            'custom_seat_layout' => ['version' => 1, 'decks' => [[
                'name' => 'Lower Deck',
                'rows' => [
                    [$this->seat(2), $this->seat(1), ['type' => 'aisle'], $this->seat(3)],
                    [$this->seat(4), $this->seat(5), ['type' => 'aisle'], ['type' => 'cr', 'row_span' => 2]],
                    [$this->seat(6), $this->seat(7), ['type' => 'aisle'], ['type' => 'covered']],
                    [$this->seat(11), $this->seat(10), $this->seat(9), $this->seat(8)],
                ],
            ]]],
        ]);
        [$pdf, $frames] = $this->renderManifest($fleet);

        $this->assertSame(1, $pdf->getCanvas()->get_page_count());
        $this->assertSame(['2', '1', '3', '4', '5', 'CR', '6', '7', '11', '10', '9', '8'], array_column($frames['manifest-seat'], 'label'));
        $rear = collect($frames['manifest-seat'])->whereIn('label', ['11', '10', '9', '8']);
        $this->assertCount(4, $rear);
        $this->assertEqualsWithDelta($rear->first()['box']['w'], $rear->last()['box']['w'], 1);
        $this->assertGreaterThan(1.8 * $frames['manifest-seat'][0]['box']['h'], $frames['comfort-room'][0]['box']['h']);
    }

    private function seat(int $number): array
    {
        return ['type' => 'seat', 'id' => '1-' . $number, 'label' => (string) $number];
    }

    private function superdeluxeFleet(): FleetType
    {
        return new FleetType([
            'name' => 'Executive Superdeluxe', 'seat_layout' => '2x1',
            'deck_seats' => [29], 'last_row' => [4], 'prefixes' => [''],
            'cr_position' => 'Right', 'cr_row' => 6, 'cr_row_covered' => 2,
            'cr_column_covered' => 1, 'cr_override_seat' => false,
        ]);
    }

    private function renderManifest(FleetType $fleet, bool $mixed = false, bool $full = false, array $lockLabels = []): array
    {
        $service = new SeatLayoutService();
        $layout = $service->layout($fleet);
        $seats = collect();
        $locks = collect();
        if ($mixed) {
            foreach ($layout['seat_ids'] as $index => $seatId) {
                if (!$full && $index > 3) {
                    break;
                }
                $seats->put($seatId, [
                    'reference' => 116079 + $index, 'passenger_name' => 'John Voltaire Maximo',
                    'passenger_id' => '1889', 'passenger_type' => 'Senior Citizen',
                    'discount_applied' => true, 'destination' => 'BALLESTEROS', 'km_post' => 595,
                    'pending_payment' => $index === 2, 'online_booking' => $index === 0,
                    'pnr' => 'GV-TEST123', 'booking_channel' => $index === 0 ? 'Online' : 'Kiosk',
                    'matches' => true,
                ]);
            }
            $lockIds = $lockLabels
                ? array_map(fn (string $label) => $service->canonicalSeatId($fleet, $label), $lockLabels)
                : [$layout['seat_ids'][4]];
            foreach ($lockIds as $seatId) {
                $locks->put($seatId, [
                    'reason' => 'Passenger name: Sir Manning. Passenger type: REG. Payment status: To be paid.',
                    'authorized_by' => 'Disp. Siazon',
                ]);
                $seats->forget($seatId);
            }
            $seats->forget($layout['seat_ids'][5]);
            $fleet->disabled_seats = [$layout['seat_ids'][5]];
            $layout = $service->layout($fleet);
        }
        $data = [
            'trip' => (object) [
                'id' => 1, 'fleetType' => $fleet,
                'startFrom' => (object) ['name' => 'SAMPALOC'],
                'endTo' => (object) ['name' => 'BALLESTEROS'],
                'schedule' => (object) ['start_from' => '19:20:00'],
                'route' => (object) ['distance' => 595],
            ],
            'date' => '2026-12-01', 'search' => '', 'seatManifest' => $seats, 'lockedSeats' => $locks,
            'manifestLayout' => $layout, 'manifestPrint' => $service->manifestPrintSizing($layout),
            'stats' => array_fill_keys(['capacity', 'booked', 'blocked', 'locked', 'online', 'vacant', 'discounted'], 0),
        ];
        $pdf = app('dompdf.wrapper')->loadView('admin.pdf.manifest-seat-layout-pdf', $data)->setPaper('legal');
        $frames = [];
        $pdf->getDomPDF()->setCallbacks([[
            'event' => 'end_frame',
            'f' => function (Frame $frame, Canvas $canvas) use (&$frames): void {
                $node = $frame->get_node();
                if (!$node instanceof \DOMElement || !$node->hasAttribute('class')) {
                    return;
                }
                $style = $frame->get_style();
                $xpath = new \DOMXPath($node->ownerDocument);
                $label = $xpath->query(
                    './/span[@class="manifest-seat-number"]', $node
                )->item(0)?->textContent;
                $seat = $xpath->query(
                    'ancestor::td[contains(concat(" ", normalize-space(@class), " "), " manifest-seat ")][1]//span[@class="manifest-seat-number"]',
                    $node
                )->item(0)?->textContent;
                foreach (explode(' ', $node->getAttribute('class')) as $class) {
                    $frames[$class][] = [
                        'label' => $label, 'text' => trim($node->textContent), 'box' => $frame->get_border_box(),
                        'background' => $style->background_color, 'color' => $style->color,
                        'font_size' => $style->font_size, 'text_align' => $style->text_align,
                        'seat' => $seat, 'page' => $canvas->get_page_number(),
                    ];
                }
            },
        ]]);
        $output = $pdf->output();

        return [$pdf, $frames, $data, $output];
    }

    private function assertColor(string $hex, array $color): void
    {
        $this->assertSame(strtolower($hex) . 'ff', strtolower($color['hex']));
    }

    private function assertSeatContentsFit(array $frames): void
    {
        $seats = collect($frames['manifest-seat'])->keyBy(fn (array $seat) => $seat['page'] . ':' . $seat['label']);
        foreach ([
            'manifest-reference', 'manifest-passenger-name', 'manifest-passenger-id',
            'manifest-passenger-dropoff', 'manifest-km-post', 'manifest-type',
            'manifest-lock-details', 'manifest-seat-status', 'manifest-pending-details',
        ] as $class) {
            foreach ($frames[$class] ?? [] as $frame) {
                $seat = $seats[$frame['page'] . ':' . $frame['seat']]['box'];
                $box = $frame['box'];
                $message = "{$class} overflows seat {$frame['seat']}.";
                $this->assertGreaterThanOrEqual($seat['x'] - 1, $box['x'], $message);
                $this->assertGreaterThanOrEqual($seat['y'] - 1, $box['y'], $message);
                $this->assertLessThanOrEqual($seat['x'] + $seat['w'] + 1, $box['x'] + $box['w'], $message);
                $this->assertLessThanOrEqual($seat['y'] + $seat['h'] + 1, $box['y'] + $box['h'], $message);
            }
        }
    }
}
