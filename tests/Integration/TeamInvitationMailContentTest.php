<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Models\EmailTemplate;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Models\Venue;
use App\Services\EmailTemplates;
use App\Services\TeamInvitations;
use Carbon\Carbon;
use Tests\Integration\Concerns\CreatesEventFixtures;

class TeamInvitationMailContentTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @var User */
    private $captain;

    /** @var Group */
    private $group;

    /** @var Venue */
    private $venue;

    /** @var \App\Models\Organisation */
    private $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = $this->createOrganisation();
        $this->captain = $this->createUser();
        $this->captain->username = 'Kapitein';
        $this->captain->save();
        $this->venue = $this->createVenue($this->captain);

        $this->group = new Group();
        $this->group->name = 'Test team';
        $this->group->save();

        $member = new GroupMember();
        $member->group()->associate($this->group);
        $member->user()->associate($this->captain);
        $member->role = GroupMemberRoles::ADMIN;
        $member->save();
    }

    private function createUpcomingOrder(): Order
    {
        $event = $this->createEvent($this->organisation);
        $event->name = 'Grote Herfstquiz';
        $event->venue()->associate($this->venue);
        $event->save();
        $event->eventDates()->delete();
        $event->unsetRelation('eventDates');
        $event->eventDates()->create([
            'startDate' => Carbon::now()->addDays(10),
            'endDate' => Carbon::now()->addDays(10)->addHours(4),
        ]);

        $order = new Order();
        $order->event()->associate($event);
        $order->group()->associate($this->group);
        $order->user()->associate($this->captain);
        $order->ticketCategory()->associate($this->createTicketCategory($event, 10));
        $order->state = Order::STATE_ACCEPTED;
        $order->save();

        return $order;
    }

    private function invite(): GroupMember
    {
        return app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');
    }

    public function testMailNamesTheUpcomingQuizAndLinksStraightToAccept()
    {
        $order = $this->createUpcomingOrder();
        $invitation = $this->invite();
        $body = $this->catlabApi->sendEmailCalls[0]['body'];

        $this->assertStringContainsString('Grote Herfstquiz', $body);
        $this->assertStringContainsString($order->event->startDate->copy()->locale('nl')->translatedFormat('l j F Y'), $body);
        $this->assertStringContainsString('Ik speel mee', $body);
        $this->assertStringContainsString('/invitations/' . $invitation->id . '/' . $invitation->token . '/accept', $body);
        $this->assertStringContainsString('agendabestand', $body);
        $this->assertStringNotContainsString($this->venue->getAddressFull(), $body);
    }

    public function testMailWithoutUpcomingQuizStillNamesTheTeam()
    {
        $this->invite();
        $body = $this->catlabApi->sendEmailCalls[0]['body'];

        $this->assertStringContainsString('Test team', $body);
        $this->assertStringNotContainsString('<ul', $body);
        $this->assertStringNotContainsString('agendabestand', $body);
    }

    public function testInviterWithoutUsernameIsShownAsTheTeam()
    {
        $this->captain->username = '';
        $this->captain->save();

        $this->invite();
        $body = $this->catlabApi->sendEmailCalls[0]['body'];

        $this->assertStringContainsString('Team Test team nodigt je uit om mee te spelen.', $body);
        $this->assertStringNotContainsString(' heeft je', $body);
        // The team is named in the sentence and once more on its own line, never twice in one sentence.
        $this->assertSame(2, substr_count($body, 'Test team'));
    }

    public function testOwnOrganisationTextCanUseTeamEvents()
    {
        $this->createUpcomingOrder();

        $template = new EmailTemplate([
            'type' => EmailTemplates::GROUP_INVITE,
            'name' => 'Eigen',
            'subject' => 'Uitnodiging',
            'content' => '<p>Speel mee:</p>{{ team.events }}'
        ]);
        $template->organisation()->associate($this->organisation);
        $template->save();

        $this->invite();
        $body = $this->catlabApi->sendEmailCalls[0]['body'];

        $this->assertStringContainsString('Grote Herfstquiz', $body);
    }
}
