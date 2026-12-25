<?php

namespace Tests\Unit;

use App\Models\EventDate;
use App\Models\Order;
use App\Models\TicketCategory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

/**
 * Campaign games (QuizWitz) get a play link at confirmation. Buyers must be
 * able to recover it from "Mijn tickets", but only once paid and once the
 * quiz is open.
 */
class OrderPlayLinkTest extends TestCase
{
    private function order(string $state, ?string $playLink, ?string $start): Order
    {
        $dates = new Collection();
        if ($start) {
            $date = new EventDate();
            $date->startDate = Carbon::parse($start);
            $dates->push($date);
        }

        $category = new TicketCategory();
        $category->setRelation('eventDates', $dates);

        $order = new Order();
        $order->state = $state;
        $order->play_link = $playLink;
        $order->setRelation('ticketCategory', $category);
        return $order;
    }

    public function testPaidOrderShowsPlayLink()
    {
        $order = $this->order(Order::STATE_ACCEPTED, 'https://example.com/play', '-1 day');

        $this->assertSame('https://example.com/play', $order->getAvailablePlayLink());
        $this->assertNull($order->getPlayableFrom());
    }

    public function testPackageWithoutDatesShowsPlayLink()
    {
        $order = $this->order(Order::STATE_ACCEPTED, 'https://example.com/play', null);

        $this->assertSame('https://example.com/play', $order->getAvailablePlayLink());
    }

    public function testUnpaidOrderHidesPlayLink()
    {
        $order = $this->order(Order::STATE_PENDING, 'https://example.com/play', null);

        $this->assertNull($order->getAvailablePlayLink());
    }

    public function testQuizThatOpensLaterHidesPlayLinkUntilThen()
    {
        $order = $this->order(Order::STATE_ACCEPTED, 'https://example.com/play', '+3 days');

        $this->assertNull($order->getAvailablePlayLink());
        $this->assertTrue($order->getPlayableFrom()->isFuture());
    }

    public function testOrderWithoutPlayLink()
    {
        $order = $this->order(Order::STATE_ACCEPTED, null, null);

        $this->assertNull($order->getAvailablePlayLink());
        $this->assertNull($order->getPlayableFrom());
    }
}
