<?php

namespace Tests\Unit;

use App\Models\Event;
use App\Models\EventDate;
use App\Models\TicketCategory;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

/**
 * A quiz that is over takes no orders and shows no price: the event page
 * kept its order button, tickets and offers after the last date.
 */
class EventFinishedTest extends TestCase
{
    private function eventEnding(string $end): Event
    {
        $date = new EventDate();
        $date->startDate = Carbon::parse($end)->subHours(3);
        $date->endDate = Carbon::parse($end);

        $event = new Event();
        $event->id = 1;
        $event->name = 'Quiz';
        $event->setRelation('eventDates', new Collection([ $date ]));
        $event->setRelation('ticketCategories', new Collection([ new TicketCategory() ]));
        $event->setRelation('presenters', new Collection());
        $event->setRelation('series', null);
        $event->setRelation('organisation', new \App\Models\Organisation());
        $event->setRelation('venue', null);
        $event->setRelation('poster', null);
        $event->setRelation('logo', null);
        $event->setRelation('livestream', null);
        $event->setRelation('authors', new Collection());
        return $event;
    }

    public function testFinishedEventCannotRegister()
    {
        $event = $this->eventEnding('-2 days');

        $this->assertTrue($event->isFinished());
        $this->assertFalse($event->canRegister());
        $this->assertFalse($event->willSell());
    }

    public function testUpcomingEventCanRegister()
    {
        $event = $this->eventEnding('+2 days');

        $this->assertFalse($event->isFinished());
        $this->assertTrue($event->canRegister());
    }

    public function testFinishedEventHasNoOffersInJsonLd()
    {
        $jsonLd = $this->eventEnding('-2 days')->getJsonLD();

        $this->assertArrayNotHasKey('offers', $jsonLd);
        $this->assertArrayNotHasKey('isAccessibleForFree', $jsonLd);
    }
}
