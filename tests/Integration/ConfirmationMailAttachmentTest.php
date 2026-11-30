<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Events\GroupMemberJoined;
use App\Events\OrderCancelled;
use App\Events\OrderConfirmed;
use App\Models\GroupMember;
use App\Models\Order;
use App\Services\OrderCalendar;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * The confirmation mail carries the order's dates as an .ics file, and a
 * problem with that file must never keep the mail from going out.
 */
class ConfirmationMailAttachmentTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /**
     * Buy a free ticket, which sends the confirmation mail right away.
     *
     * @return array [Order, User]
     */
    private function buyTicket(?callable $configureEvent = null, bool $withDates = true): array
    {
        $event = $this->createEvent($this->createOrganisation());
        if ($configureEvent) {
            $configureEvent($event);
            $event->save();
        }

        $category = $this->createTicketCategory($event, 0.0);
        if ($withDates) {
            $category->eventDates()->sync($event->eventDates->pluck('id'));
        }
        $user = $this->createUser();

        $this->actingAs($user)->post("/events/{$event->id}/register/{$category->id}/process");
        $order = Order::query()->orderBy('id', 'desc')->firstOrFail();
        $this->assertEquals(Order::STATE_ACCEPTED, $order->state);

        return [ $order, $user ];
    }

    private function response(int $status): Response
    {
        return new Response($status, [], 'accounts says no');
    }

    private function clientException(int $status): ClientException
    {
        return new ClientException('Client error', new Request('POST', 'mail'), $this->response($status));
    }

    public function testConfirmationMailCarriesTheCalendarFile()
    {
        $this->buyTicket();

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $call = $this->catlabApi->sendEmailCalls[0];

        $this->assertCount(1, $call['attachments']);
        $this->assertSame('text/calendar', $call['attachments'][0]['contentType']);
        $this->assertStringEndsWith('.ics', $call['attachments'][0]['filename']);
        $this->assertStringStartsWith('BEGIN:VCALENDAR', $call['attachments'][0]['content']);
    }

    public function testPlayLinkConfirmationCarriesTheCalendarFile()
    {
        [ $order ] = $this->buyTicket();

        $this->catlabApi->sendEmailCalls = [];
        $order->play_link = 'https://quizwitz.example/play/abc?lang=nl';
        $order->save();

        event(new OrderConfirmed($order->fresh()));

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertStringContainsString('quizwitz.example/play/abc', $this->catlabApi->sendEmailCalls[0]['body']);
        $this->assertCount(1, $this->catlabApi->sendEmailCalls[0]['attachments']);
    }

    public function testMailAfterJoiningATeamCarriesTheCalendarFile()
    {
        [ $order ] = $this->buyTicket();

        // The ticket was bought without a team: give the order one.
        $group = new \App\Models\Group();
        $group->name = 'De Slimmeriken';
        $group->save();
        $order->group()->associate($group);
        $order->save();

        $teammate = $this->createUser();
        $member = new GroupMember([ 'role' => GroupMemberRoles::MEMBER ]);
        $member->user()->associate($teammate);
        $member->group()->associate($group);
        $member->save();

        $this->catlabApi->sendEmailCalls = [];
        event(new GroupMemberJoined($group->fresh(), $member));

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertCount(1, $this->catlabApi->sendEmailCalls[0]['attachments']);
    }

    public function testEventWithoutAStartTimeGetsNoAttachment()
    {
        $this->buyTicket(null, false);

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertSame([], $this->catlabApi->sendEmailCalls[0]['attachments']);
    }

    public function testCancellationMailHasNoAttachment()
    {
        [ $order ] = $this->buyTicket();
        $this->catlabApi->sendEmailCalls = [];

        event(new OrderCancelled($order, true));

        $this->assertNotEmpty($this->catlabApi->sendEmailCalls);
        foreach ($this->catlabApi->sendEmailCalls as $call) {
            $this->assertSame([], $call['attachments']);
        }
    }

    public function testMailGoesOutWithoutTheFileWhenTheCalendarFails()
    {
        $this->app->bind(OrderCalendar::class, function () {
            return new class extends OrderCalendar {
                public function attachments(Order $order): array
                {
                    throw new \RuntimeException('calendar broke');
                }
            };
        });

        Log::spy();

        $this->buyTicket();

        Log::shouldHaveReceived('error')->withArgs(function ($e) {
            return $e instanceof \RuntimeException && $e->getMessage() === 'calendar broke';
        })->once();
        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertSame([], $this->catlabApi->sendEmailCalls[0]['attachments']);
    }

    public function testMailIsSentAgainWithoutTheFileWhenAccountsAnswers400()
    {
        $this->catlabApi->sendEmailExceptionWithAttachments = $this->clientException(400);
        Log::spy();

        $this->buyTicket();

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            return ($context['body'] ?? null) === 'accounts says no';
        })->once();
        $this->assertSame(2, $this->catlabApi->sendEmailAttempts);

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertSame([], $this->catlabApi->sendEmailCalls[0]['attachments']);
    }

    public function testA429IsNotRetried()
    {
        $this->catlabApi->sendEmailException = $this->clientException(429);

        $this->buyTicket();

        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
        $this->assertSame(1, $this->catlabApi->sendEmailAttempts);
    }

    public function testA400WithoutAttachmentsIsNotRetried()
    {
        $this->catlabApi->sendEmailException = $this->clientException(400);

        $this->buyTicket(null, false);

        $this->assertSame(1, $this->catlabApi->sendEmailAttempts);
    }
}
