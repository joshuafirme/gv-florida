<?php

namespace Tests\Unit;

use App\Services\SeatLayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeatConfirmationDeckLabelsTest extends TestCase
{
    #[DataProvider('layoutCases')]
    public function test_confirmation_labels_follow_the_actual_layout_for_online_and_kiosk(array $fleet, array $expected): void
    {
        $layout = app(SeatLayoutService::class)->layout($fleet);
        $view = file_get_contents(resource_path('views/templates/basic/book_ticket.blade.php'));
        $start = strpos($view, '@php');
        $end = strpos($view, '@endphp', $start) + strlen('@endphp');
        $setup = substr($view, $start, $end - $start);

        foreach ([null, 7] as $kioskId) {
            $this->app->instance('request', Request::create('/ticket/1/test', 'GET', [
                'kiosk_id' => $kioskId, 'date_of_journey' => '01/02/2027',
            ]));
            $rendered = Blade::render($setup . '@json($confirmationDeckNames)', [
                'seatLayout' => $layout,
                'trip' => (object) [
                    'startFrom' => (object) ['id' => 1],
                    'endTo' => (object) ['id' => 2],
                ],
            ]);

            $this->assertSame($expected, json_decode(trim($rendered), true, 512, JSON_THROW_ON_ERROR));
        }

        $this->assertStringContainsString('const confirmationDeckNames = @json($confirmationDeckNames);', $view);
    }

    public static function layoutCases(): array
    {
        return [
            'single deck with a sleeper name and D prefix' => [[
                'name' => 'Regular Sleeper', 'seat_layout' => '2x2', 'deck_seats' => [4], 'prefixes' => ['D'],
            ], []],
            'two decks with a superdeluxe name' => [[
                'name' => 'Superdeluxe', 'seat_layout' => '2x1', 'deck_seats' => [3, 3], 'prefixes' => ['D', 'U'],
            ], [1 => 'Lower Deck', 2 => 'Upper Deck']],
            'single custom deck named Upper Deck' => [[
                'name' => 'Custom Single', 'seat_layout' => '1x1', 'deck_seats' => [1],
                'custom_seat_layout' => ['version' => 1, 'decks' => [[
                    'name' => 'Upper Deck', 'rows' => [[['type' => 'seat', 'id' => '1-14', 'label' => '14']]],
                ]]],
            ], []],
            'two custom decks retain their configured names' => [[
                'name' => 'Custom Double', 'seat_layout' => '1x1', 'deck_seats' => [1, 1],
                'custom_seat_layout' => ['version' => 1, 'decks' => [
                    ['name' => 'Lower Deck', 'rows' => [[['type' => 'seat', 'id' => '1-D1', 'label' => 'D1']]]],
                    ['name' => 'Upper Deck', 'rows' => [[['type' => 'seat', 'id' => '2-U1', 'label' => 'U1']]]],
                ]],
            ], [1 => 'Lower Deck', 2 => 'Upper Deck']],
        ];
    }
}
