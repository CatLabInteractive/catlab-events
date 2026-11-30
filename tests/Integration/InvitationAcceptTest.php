<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\TeamInvitations;
use Carbon\Carbon;
use Tests\Integration\Concerns\CreatesEventFixtures;

class InvitationAcceptTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @var User */
    private $captain;

    /** @var User */
    private $invitee;

    /** @var Group */
    private $group;

    /** @var Order */
    private $order;

    /** @var GroupMember */
    private $invitation;

    protected function setUp(): void
    {
        parent::setUp();

        $organisation = $this->createOrganisation();
        $this->captain = $this->createUser();
        $this->captain->username = 'Kapitein';
        $this->captain->save();
        $this->invitee = $this->createUser();
        $venue = $this->createVenue($this->captain);

        $this->group = new Group();
        $this->group->name = 'Test team';
        $this->group->save();

        $member = new GroupMember();
        $member->group()->associate($this->group);
        $member->user()->associate($this->captain);
        $member->role = GroupMemberRoles::ADMIN;
        $member->save();

        $event = $this->createEvent($organisation);
        $event->name = 'Grote Herfstquiz';
        $event->venue()->associate($venue);
        $event->save();
        $event->eventDates()->delete();
        $event->unsetRelation('eventDates');
        $event->eventDates()->create([
            'startDate' => Carbon::now()->addDays(10),
            'endDate' => Carbon::now()->addDays(10)->addHours(4),
        ]);

        $this->order = new Order();
        $this->order->event()->associate($event);
        $this->order->group()->associate($this->group);
        $this->order->user()->associate($this->captain);
        $this->order->ticketCategory()->associate($this->createTicketCategory($event, 10));
        $this->order->state = Order::STATE_ACCEPTED;
        $this->order->save();

        $this->invitation = app(TeamInvitations::class)
            ->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');
        $this->catlabApi->sendEmailCalls = [];
    }

    private function acceptUrl(): string
    {
        return '/invitations/' . $this->invitation->id . '/' . $this->invitation->token . '/accept';
    }

    public function testOldInvitationLinkRedirectsToAccept()
    {
        $this->get('/invitations/' . $this->invitation->id . '/' . $this->invitation->token)
            ->assertRedirect(action('GroupController@acceptInvitation', [ $this->invitation->id, $this->invitation->token ]));
    }

    public function testAcceptMakesTheUserAMemberAndShowsTheWelcomePage()
    {
        $this->actingAs($this->invitee)->get($this->acceptUrl())
            ->assertRedirect(action('GroupController@welcome', [ $this->group->id ]));

        $this->assertTrue($this->group->fresh()->isMember($this->invitee));

        $calendar = '/orders/' . $this->order->id . '/calendar.ics';
        $this->actingAs($this->invitee)->get('/groups/' . $this->group->id . '/welcome')
            ->assertOk()
            ->assertSee('Je bent erbij')
            ->assertSee('Je krijgt de bevestiging ook per mail.')
            ->assertSee('Grote Herfstquiz')
            ->assertSee($calendar);

        // The link carries no signature: being a team member is enough.
        $this->actingAs($this->invitee)->get($calendar)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8');
    }

    public function testAcceptSendsTheConfirmationMailOfTheUpcomingOrder()
    {
        $this->actingAs($this->invitee)->get($this->acceptUrl());

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
    }

    /**
     * The mail after joining carries a signed link to the order's thanks
     * page, so it must be built from the team's own order, never from a row
     * whose id was taken from another table.
     */
    public function testTheMailAfterJoiningLinksToTheTeamsOwnOrder()
    {
        // setUp made the order and the event with the same id on a fresh
        // database. Make a team order whose id differs from its event's id.
        $organisation = $this->createOrganisation();
        for ($i = 0; $i < 3; $i++) {
            $this->createEvent($organisation);
        }
        $event = $this->createEvent($organisation);

        $this->order->state = Order::STATE_CANCELLED;
        $this->order->save();

        $order = new Order();
        $order->event()->associate($event);
        $order->group()->associate($this->group);
        $order->user()->associate($this->captain);
        $order->ticketCategory()->associate($this->createTicketCategory($event, 10));
        $order->state = Order::STATE_ACCEPTED;
        $order->save();
        $order->ticketCategory->eventDates()->sync($event->eventDates->pluck('id'));

        $this->assertNotEquals($event->id, $order->id);

        $this->actingAs($this->invitee)->get($this->acceptUrl());

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $call = $this->catlabApi->sendEmailCalls[0];
        $this->assertSame($this->invitee->email, $call['target']);
        $this->assertStringContainsString(e($order->fresh()->getInviteUrl()), $call['body']);
        $this->assertCount(1, $call['attachments']);
        $this->assertStringContainsString('UID:order-' . $order->id . '-date-', $call['attachments'][0]['content']);
    }

    /**
     * An event with one ticket category per date: the invitation mail and
     * the welcome page name the order's own date, as the .ics file does.
     */
    public function testInvitationMailAndWelcomePageShowTheOrdersOwnDate()
    {
        $event = $this->order->event;
        $first = $event->eventDates()->firstOrFail();
        $second = $event->eventDates()->create([
            'startDate' => Carbon::now()->addDays(20)->setTime(20, 0),
            'endDate' => Carbon::now()->addDays(20)->setTime(23, 0),
        ]);
        $category = $this->createTicketCategory($event, 10);
        $category->eventDates()->sync([ $second->id ]);
        $this->order->ticketCategory()->associate($category);
        $this->order->save();

        $this->assertEquals($second->startDate, $this->order->fresh()->getFirstStartDate());

        $mailFormat = function ($date) {
            return (new Carbon($date))->translatedFormat('l j F Y');
        };
        $pageFormat = function ($date) {
            return (new Carbon($date))->locale('nl')->translatedFormat('l j F Y \o\m H:i');
        };

        $invitation = app(TeamInvitations::class)
            ->invite($this->group, $this->captain, 'Tweede', 'tweede@example.com');
        $body = $this->catlabApi->sendEmailCalls[0]['body'];
        $this->assertStringContainsString($mailFormat($second->startDate), $body);
        $this->assertStringNotContainsString($mailFormat($first->startDate), $body);

        $this->actingAs($this->invitee)
            ->get('/invitations/' . $invitation->id . '/' . $invitation->token . '/accept');
        $this->actingAs($this->invitee)->get('/groups/' . $this->group->id . '/welcome')
            ->assertOk()
            ->assertSee($pageFormat($second->startDate))
            ->assertDontSee($pageFormat($first->startDate));
    }

    public function testWelcomePageIsForMembersOnly()
    {
        $this->actingAs($this->invitee)->get('/groups/' . $this->group->id . '/welcome')
            ->assertStatus(403);
    }

    public function testWithdrawnInvitationLinkShowsAMessage()
    {
        $url = $this->acceptUrl();
        $this->invitation->delete();

        $this->actingAs($this->invitee)->get($url)
            ->assertStatus(403)
            ->assertSee('niet geldig');
    }

    public function testAcceptWithAWrongTokenChangesNothing()
    {
        $this->actingAs($this->invitee)
            ->get('/invitations/' . $this->invitation->id . '/wrong-token/accept')
            ->assertRedirect(action('GroupController@show', [ $this->group->id ]));

        $this->assertFalse($this->group->fresh()->isMember($this->invitee));
    }

    public function testAMemberWhoAcceptsAgainGoesToTheWelcomePage()
    {
        $existing = new GroupMember();
        $existing->group()->associate($this->group);
        $existing->user()->associate($this->invitee);
        $existing->role = GroupMemberRoles::MEMBER;
        $existing->save();

        $this->actingAs($this->invitee)->get($this->acceptUrl())
            ->assertRedirect(action('GroupController@welcome', [ $this->group->id ]));
    }
}
