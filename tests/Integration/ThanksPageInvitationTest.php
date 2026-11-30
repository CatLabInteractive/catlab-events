<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Exceptions\Groups\InvitationException;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\TeamInvitations;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * The buyer invites teammates from the thanks page, also when the page was
 * opened with the signed URL only (paying on another device).
 */
class ThanksPageInvitationTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @return Order a paid guest order with a team */
    private function teamOrder(bool $accepted = true): Order
    {
        $event = $this->createEvent($this->createOrganisation());
        $event->requires_team = true;
        $event->save();
        $category = $this->createTicketCategory($event, 15.0);
        $this->createUser();

        $this->post("/events/{$event->id}/register", [
            'category' => $category->id,
            'email' => 'guest@example.test',
            'team' => 'De Slimmeriken',
        ])->assertRedirect();

        // The thanks page re-syncs the order with accounts, which must agree.
        $this->catlabApi->orderStatus = $accepted ? 'ACCEPTED' : 'PENDING';

        $order = Order::query()->firstOrFail();
        if ($accepted) {
            $order->state = Order::STATE_ACCEPTED;
            $order->save();
        }

        return $order->fresh();
    }

    private function addMember(Group $group, User $user): GroupMember
    {
        $member = new GroupMember([ 'role' => GroupMemberRoles::MEMBER ]);
        $member->user()->associate($user);
        $member->group()->associate($group);
        $member->save();
        $group->unsetRelation('members');
        return $member;
    }

    private function openInvitation(Order $order, string $email = 'an@example.com'): GroupMember
    {
        return app(TeamInvitations::class)->invite($order->group, $order->user, 'An', $email);
    }

    private function openCount(Order $order): int
    {
        return GroupMember::where('group_id', $order->group_id)->whereNull('user_id')->count();
    }

    private function invitePost(Order $order, array $members, array $extra = [])
    {
        return $this->post('/orders/' . $order->id . '/invitations', array_merge([
            'sig' => $order->thanksSignature(),
            'members' => $members,
        ], $extra));
    }

    public function testThanksPageOfATeamOrderShowsTheInvitationBlock()
    {
        $order = $this->teamOrder();

        $this->get($order->getThanksUrl())
            ->assertStatus(200)
            ->assertSee('Nodig je teamgenoten uit')
            ->assertSee('members[0][email]', false)
            ->assertSee('members[2][email]', false);
    }

    public function testOrderWithoutATeamShowsNoBlock()
    {
        $order = $this->teamOrder();
        $order->group_id = null;
        $order->save();

        $this->get($order->getThanksUrl())
            ->assertStatus(200)
            ->assertDontSee('Nodig je teamgenoten uit');
    }

    public function testPendingOrderShowsNoBlock()
    {
        $order = $this->teamOrder(false);
        $this->assertTrue($order->isPending());

        $this->get($order->getThanksUrl())
            ->assertStatus(200)
            ->assertDontSee('Nodig je teamgenoten uit');
    }

    public function testVisitorWithTheSignedUrlInvitesOnBehalfOfTheBuyer()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [
            [ 'name' => 'An', 'email' => 'an@example.com' ],
            [ 'name' => '', 'email' => '' ],
            [ 'name' => 'Bo', 'email' => 'bo@example.com' ],
        ])->assertRedirect($order->getInviteUrl());

        $this->assertCount(2, $this->catlabApi->sendEmailCalls);
        $this->assertSame($order->user_id, $this->catlabApi->sendEmailCalls[0]['user']->id);
        $this->assertSame(2, $this->openCount($order));
        // Only the signed URL, no login: the results are masked like the list.
        $this->assertSame([ 'a***@example.com', 'b***@example.com' ], session('invitationResults')['sent']);
    }

    public function testInviteUrlIsTheThanksUrlWithAnAnchor()
    {
        $order = $this->teamOrder();
        $this->assertSame($order->getThanksUrl() . '#teamgenoten', $order->getInviteUrl());
    }

    public function testLoggedInMemberIsTheInviter()
    {
        $order = $this->teamOrder();
        $member = $this->createUser();
        $this->addMember($order->group, $member);

        $this->actingAs($member)->post('/orders/' . $order->id . '/invitations', [
            'members' => [ [ 'name' => 'An', 'email' => 'an@example.com' ] ],
        ])->assertRedirect($order->getInviteUrl());

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $this->assertSame($member->id, $this->catlabApi->sendEmailCalls[0]['user']->id);
    }

    public function testInviteWithoutSignatureOrLoginIsRefused()
    {
        $order = $this->teamOrder();

        $this->post('/orders/' . $order->id . '/invitations', [
            'members' => [ [ 'name' => 'An', 'email' => 'an@example.com' ] ],
        ])->assertStatus(403);

        $this->invitePost($order, [ [ 'name' => 'An', 'email' => 'an@example.com' ] ], [ 'sig' => 'wrong' ])
            ->assertStatus(403);

        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
        $this->assertSame(0, $this->openCount($order));
    }

    public function testInviteOnAPendingOrderIs404()
    {
        $order = $this->teamOrder(false);

        $this->invitePost($order, [ [ 'name' => 'An', 'email' => 'an@example.com' ] ])->assertStatus(404);
        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
    }

    public function testInviteOnAnOrderWithoutATeamIs404()
    {
        $order = $this->teamOrder();
        $order->group_id = null;
        $order->save();

        $this->invitePost($order, [ [ 'name' => 'An', 'email' => 'an@example.com' ] ])->assertStatus(404);
    }

    public function testOnlyEmptyRowsSendNothing()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [
            [ 'name' => '', 'email' => '' ],
            [ 'name' => ' ', 'email' => '' ],
        ])->assertRedirect($order->getInviteUrl());

        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
        $this->assertSame(0, $this->openCount($order));
    }

    public function testInvalidAddressFailsThatRowOnly()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [
            [ 'name' => 'An', 'email' => 'an@example.com' ],
            [ 'name' => 'Bo', 'email' => 'not-an-address' ],
        ])->assertRedirect($order->getInviteUrl());

        $this->assertCount(1, $this->catlabApi->sendEmailCalls);
        $results = session('invitationResults');
        $this->assertCount(1, $results['failed']);
        $this->assertSame([ 'a***@example.com' ], $results['sent']);
        $this->assertStringContainsString('geldig', $results['failed'][0]['message']);
    }

    public function testRowWithoutANameFailsThatRow()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [ [ 'name' => '', 'email' => 'an@example.com' ] ]);

        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
        $this->assertCount(1, session('invitationResults')['failed']);
    }

    public function testDuplicateAddressIsReportedAndNotMailedAgain()
    {
        $order = $this->teamOrder();
        $this->openInvitation($order);
        $this->catlabApi->sendEmailCalls = [];

        $this->invitePost($order, [ [ 'name' => 'An', 'email' => 'AN@example.com' ] ]);

        $this->assertCount(0, $this->catlabApi->sendEmailCalls);
        $this->assertSame(1, $this->openCount($order));
        $failed = session('invitationResults')['failed'];
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('al uitgenodigd', $failed[0]['message']);
    }

    public function testRateLimitStopsTheRemainingRows()
    {
        $order = $this->teamOrder();
        $this->catlabApi->sendEmailException = new ClientException(
            'Too many',
            new Request('POST', 'x'),
            new Response(429)
        );

        $this->invitePost($order, [
            [ 'name' => 'An', 'email' => 'an@example.com' ],
            [ 'name' => 'Bo', 'email' => 'bo@example.com' ],
            [ 'name' => 'Cy', 'email' => 'cy@example.com' ],
        ]);

        $this->assertSame(0, $this->openCount($order));
        $failed = session('invitationResults')['failed'];
        $this->assertCount(3, $failed);
        $this->assertSame($failed[0]['message'], $failed[2]['message']);
        $this->assertStringContainsString('te veel uitnodigingen', $failed[2]['message']);
    }

    public function testWithdrawDeletesTheOpenInvitation()
    {
        $order = $this->teamOrder();
        $invitation = $this->openInvitation($order);

        $this->post('/orders/' . $order->id . '/invitations/' . $invitation->id . '/withdraw', [
            'sig' => $order->thanksSignature(),
        ])->assertRedirect($order->getInviteUrl());

        $this->assertNull(GroupMember::find($invitation->id));
    }

    public function testWithdrawNeedsAccess()
    {
        $order = $this->teamOrder();
        $invitation = $this->openInvitation($order);

        $this->post('/orders/' . $order->id . '/invitations/' . $invitation->id . '/withdraw')
            ->assertStatus(403);

        $this->assertNotNull(GroupMember::find($invitation->id));
    }

    public function testWithdrawOfAnotherTeamsInvitationIs404()
    {
        $order = $this->teamOrder();
        $other = new Group();
        $other->name = 'Andere ploeg';
        $other->save();
        $foreign = new GroupMember([ 'role' => GroupMemberRoles::MEMBER, 'name' => 'Zo', 'email' => 'zo@example.com' ]);
        $foreign->group()->associate($other);
        $foreign->token = 'abcdefghijkl';
        $foreign->save();

        $this->post('/orders/' . $order->id . '/invitations/' . $foreign->id . '/withdraw', [
            'sig' => $order->thanksSignature(),
        ])->assertStatus(404);

        $this->assertNotNull(GroupMember::find($foreign->id));
    }

    public function testWithdrawOfAnAcceptedMemberIs404()
    {
        $order = $this->teamOrder();
        $member = $this->addMember($order->group, $this->createUser());

        $this->post('/orders/' . $order->id . '/invitations/' . $member->id . '/withdraw', [
            'sig' => $order->thanksSignature(),
        ])->assertStatus(404);

        $this->assertNotNull(GroupMember::find($member->id));
    }

    public function testAddressesAreMaskedForAVisitorWithOnlyTheSignedUrl()
    {
        $order = $this->teamOrder();
        $this->openInvitation($order);

        $this->get($order->getThanksUrl())
            ->assertSee('a***@example.com')
            ->assertDontSee('an@example.com');
    }

    public function testFlashResultsAreMaskedForAVisitorWithOnlyTheSignedUrl()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [
            [ 'name' => 'An', 'email' => 'an@example.com' ],
            [ 'name' => 'Bo', 'email' => 'bo-bad' ],
        ]);

        $this->get($order->getInviteUrl())
            ->assertSee('a***@example.com')
            ->assertDontSee('an@example.com')
            ->assertDontSee('bo-bad');
    }

    public function testBuyerSeesFullAddresses()
    {
        $order = $this->teamOrder();
        $this->openInvitation($order);

        $this->actingAs($order->user)->get($order->getThanksUrl())
            ->assertSee('an@example.com')
            ->assertDontSee('a***@example.com');
    }

    public function testFormIsHiddenWhenTheTeamHasTenOpenInvitations()
    {
        $order = $this->teamOrder();
        for ($i = 0; $i < TeamInvitations::MAX_OPEN; $i ++) {
            $this->openInvitation($order, 'p' . $i . '@example.com');
        }

        $this->actingAs($order->user)->get($order->getThanksUrl())
            ->assertDontSee('members[0][email]', false)
            ->assertSee('p9@example.com');
    }

    public function testAFailedRowIsShownWithItsName()
    {
        $order = $this->teamOrder();

        $this->invitePost($order, [ [ 'name' => 'Bo Janssens', 'email' => 'bo-bad' ] ]);

        $failed = session('invitationResults')['failed'];
        $this->assertSame('Bo Janssens', $failed[0]['name']);

        // The signed URL masks the address, so the name tells which row failed.
        $this->get($order->getInviteUrl())
            ->assertSee('Bo Janssens')
            ->assertSee('geldig');
    }

    public function testThanksPageWithAnArraySignatureStillRendersForTheBuyer()
    {
        $order = $this->teamOrder();

        $this->actingAs($order->user)
            ->get('/orders/' . $order->id . '/thanks?sig[]=x')
            ->assertStatus(200)
            ->assertSee('Nodig je teamgenoten uit');
    }

    public function testInvitationPostsAreThrottled()
    {
        $order = $this->teamOrder();

        for ($i = 0; $i < 20; $i ++) {
            $this->invitePost($order, [])->assertRedirect();
        }
        $this->invitePost($order, [])->assertStatus(429);
        $this->post('/orders/' . $order->id . '/invitations/1/withdraw', [ 'sig' => $order->thanksSignature() ])
            ->assertStatus(429);
    }
}
