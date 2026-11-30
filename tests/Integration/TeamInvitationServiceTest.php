<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Exceptions\Groups\InvitationException;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\TeamInvitations;
use Carbon\Carbon;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\Integration\Concerns\CreatesEventFixtures;

class TeamInvitationServiceTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @var User */
    private $captain;

    /** @var Group */
    private $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->captain = $this->createUser();

        $this->group = new Group();
        $this->group->name = 'Test team';
        $this->group->save();

        $captainMember = new GroupMember();
        $captainMember->group()->associate($this->group);
        $captainMember->user()->associate($this->captain);
        $captainMember->role = GroupMemberRoles::ADMIN;
        $captainMember->save();
    }

    private function openCount(): int
    {
        return GroupMember::where('group_id', $this->group->id)->whereNull('user_id')->count();
    }

    private function assertRefused(string $reason, callable $action)
    {
        try {
            $action();
            $this->fail('Expected an InvitationException');
        } catch (InvitationException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function createOrder(string $state, $startOffsetDays, $endOffsetDays = null): Order
    {
        $event = $this->createEvent($this->createOrganisation());
        $event->eventDates()->delete();
        $event->unsetRelation('eventDates');
        if ($startOffsetDays !== null) {
            $event->eventDates()->create([
                'startDate' => Carbon::now()->addDays($startOffsetDays),
                'endDate' => Carbon::now()->addDays($endOffsetDays ?? $startOffsetDays)->addHours(4),
            ]);
        }

        $order = new Order();
        $order->event()->associate($event);
        $order->group()->associate($this->group);
        $order->user()->associate($this->captain);
        $order->ticketCategory()->associate($this->createTicketCategory($event, 10));
        $order->state = $state;
        $order->save();

        return $order;
    }

    public function testInviteCreatesAnOpenInvitationAndMailsIt()
    {
        $invitation = app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');

        $this->assertNull($invitation->user_id);
        $this->assertSame(12, strlen($invitation->token));
        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertSame('invitee@example.com', $this->catlabApi->sendEmailCalls[0]['target']);
        $this->assertSame($this->captain->id, $this->catlabApi->sendEmailCalls[0]['user']->id);
    }

    public function testSameAddressInAnotherCaseIsADuplicate()
    {
        $service = app(TeamInvitations::class);
        $service->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');

        $this->assertRefused(InvitationException::DUPLICATE, function () use ($service) {
            $service->invite($this->group, $this->captain, 'Invitee', '  Invitee@Example.com ');
        });
        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
    }

    public function testAddressOfAMemberIsADuplicate()
    {
        $this->assertRefused(InvitationException::DUPLICATE, function () {
            app(TeamInvitations::class)->invite($this->group, $this->captain, 'Captain', strtoupper($this->captain->email));
        });
        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
    }

    public function testEleventhOpenInvitationIsRefused()
    {
        $service = app(TeamInvitations::class);
        for ($i = 1; $i <= TeamInvitations::MAX_OPEN; $i++) {
            $service->invite($this->group, $this->captain, 'Invitee ' . $i, 'invitee' . $i . '@example.com');
        }

        $this->assertRefused(InvitationException::LIMIT, function () use ($service) {
            $service->invite($this->group, $this->captain, 'One too many', 'toomany@example.com');
        });
        $this->assertCount(10, $this->catlabApi->sendEmailCalls);
        $this->assertSame(10, $this->openCount());
    }

    public function testFailedMailLeavesNoRow()
    {
        $this->catlabApi->sendEmailException = new ConnectException(
            'Connection timed out',
            new Request('POST', 'users/1/mail')
        );

        $this->assertRefused(InvitationException::MAIL_FAILED, function () {
            app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');
        });
        $this->assertSame(0, $this->openCount());
    }

    public function testRateLimitIsReported()
    {
        $this->catlabApi->sendEmailException = new ClientException(
            'Too many messages',
            new Request('POST', 'users/1/mail'),
            new Response(429)
        );

        $this->assertRefused(InvitationException::RATE_LIMITED, function () {
            app(TeamInvitations::class)->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');
        });
        $this->assertSame(0, $this->openCount());
    }

    public function testWithdrawDeletesAnOpenInvitationOnly()
    {
        $service = app(TeamInvitations::class);
        $invitation = $service->invite($this->group, $this->captain, 'Invitee', 'invitee@example.com');

        $service->withdraw($invitation);
        $this->assertSame(0, $this->openCount());

        $captainRow = GroupMember::where('group_id', $this->group->id)->where('user_id', $this->captain->id)->first();
        $this->expectException(\LogicException::class);
        $service->withdraw($captainRow);
    }

    public function testUpcomingOrdersSkipFinishedAndCancelledOrders()
    {
        $later = $this->createOrder(Order::STATE_ACCEPTED, 40);
        $sooner = $this->createOrder(Order::STATE_ACCEPTED, 10);
        $this->createOrder(Order::STATE_ACCEPTED, -10);
        $this->createOrder(Order::STATE_CANCELLED, 20);
        $this->createOrder(Order::STATE_ACCEPTED, null);

        $orders = app(TeamInvitations::class)->upcomingOrders($this->group);

        $this->assertSame([$sooner->id, $later->id], $orders->pluck('id')->all());
    }
}
