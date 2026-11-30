<?php

namespace Tests\Integration;

use App\Enum\GroupMemberRoles;
use App\Events\OrderCancelled;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * A teammate can accept an invitation before the buyer of a guest checkout
 * claims the team, so a team can have a plain member and no admin. The buyer
 * must still be able to claim it, and must still get the mails.
 */
class GuestTeamClaimTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    /** @return array [Order, User buyer] a paid guest order whose team has no members */
    private function paidGuestOrder(): array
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

        $order = Order::query()->firstOrFail();
        $order->state = Order::STATE_ACCEPTED;
        $order->save();

        return [ $order->fresh(), $order->user ];
    }

    private function addPlainMember(Group $group, User $user): GroupMember
    {
        $member = new GroupMember([ 'role' => GroupMemberRoles::MEMBER ]);
        $member->user()->associate($user);
        $member->group()->associate($group);
        $member->save();
        $group->unsetRelation('members');

        return $member;
    }

    private function mailTo(string $email): ?array
    {
        foreach ($this->catlabApi->sendEmailCalls as $call) {
            if ($call['target'] === $email) {
                return $call;
            }
        }
        return null;
    }

    public function testBuyerClaimsATeamThatAlreadyHasAPlainMember()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $teammate = $this->createUser();
        $this->addPlainMember($order->group, $teammate);

        $this->actingAs($buyer)->get('/orders/' . $order->id . '/claim')->assertRedirect();

        $group = $order->group->fresh();
        $this->assertTrue($group->isAdmin($buyer));
        $this->assertFalse($group->isAdmin($teammate));
    }

    public function testLoginClaimsATeamThatAlreadyHasAPlainMember()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $teammate = $this->createUser();
        $this->addPlainMember($order->group, $teammate);

        event(new Login('web', $buyer, false));

        $group = $order->group->fresh();
        $this->assertTrue($group->isAdmin($buyer));
        $this->assertFalse($group->isAdmin($teammate));
    }

    public function testBuyerWhoIsAPlainMemberIsPromotedNotDuplicated()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $this->addPlainMember($order->group, $buyer);

        $this->actingAs($buyer)->get('/orders/' . $order->id . '/claim')->assertRedirect();

        $rows = GroupMember::query()->where('group_id', $order->group_id)->where('user_id', $buyer->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(GroupMemberRoles::ADMIN, $rows[0]->role);
    }

    public function testTeamWithAnAdminIsNotClaimed()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $admin = $this->createUser();
        $order->group->addAdmin($admin);

        $this->actingAs($buyer)->get('/orders/' . $order->id . '/claim')->assertRedirect();
        event(new Login('web', $buyer, false));

        $group = $order->group->fresh();
        $this->assertFalse($group->isMember($buyer));
        $this->assertTrue($group->isAdmin($admin));
    }

    public function testBuyerOfAnAdminlessTeamStillGetsTheConfirmationMail()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $teammate = $this->createUser();
        $this->addPlainMember($order->group, $teammate);

        $this->catlabApi->orderStatus = 'ACCEPTED';
        $order->state = Order::STATE_PENDING;
        $order->save();
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
        $this->assertContains($buyer->email, $targets);
        $this->assertContains($teammate->email, $targets);
        $this->assertStringContainsString('Team beheren', $this->mailTo($buyer->email)['body']);
        $this->assertStringNotContainsString('Team beheren', $this->mailTo($teammate->email)['body']);
    }

    public function testBuyerWhoIsAPlainMemberGetsTheConfirmationMailOnce()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $this->addPlainMember($order->group, $buyer);

        $this->catlabApi->orderStatus = 'ACCEPTED';
        $order->state = Order::STATE_PENDING;
        $order->save();
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
        $this->assertSame([ $buyer->email ], $targets);
    }

    public function testBuyerOfAnAdminlessTeamStillGetsTheCancellationMail()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $teammate = $this->createUser();
        $this->addPlainMember($order->group, $teammate);

        event(new OrderCancelled($order, true));

        // The buyer is not a member, but still gets it; the member gets it
        // at their own address.
        $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
        sort($targets);
        $expected = [ $buyer->email, $teammate->email ];
        sort($expected);
        $this->assertSame($expected, $targets);
    }

    public function testEachMemberGetsTheCancellationMailOnceAtTheirOwnAddress()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $this->addPlainMember($order->group, $buyer);
        $second = $this->createUser();
        $this->addPlainMember($order->group, $second);
        $third = $this->createUser();
        $this->addPlainMember($order->group, $third);

        event(new OrderCancelled($order->fresh(), true));

        $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
        sort($targets);
        $expected = [ $buyer->email, $second->email, $third->email ];
        sort($expected);
        $this->assertSame($expected, $targets);
    }

    public function testBuyerOfANonGuestOrderGetsNoClaimMail()
    {
        [ $order, $buyer ] = $this->paidGuestOrder();
        $order->is_guest_checkout = false;
        $order->state = Order::STATE_PENDING;
        $order->save();
        $teammate = $this->createUser();
        $this->addPlainMember($order->group, $teammate);

        $this->catlabApi->orderStatus = 'ACCEPTED';
        $this->get("/orders/{$order->id}/sync?sig=" . $order->syncSignature())->assertStatus(200);

        $targets = array_column($this->catlabApi->sendEmailCalls, 'target');
        $this->assertSame([ $teammate->email ], $targets);
        foreach ($this->catlabApi->sendEmailCalls as $call) {
            $this->assertStringNotContainsString('Team beheren', $call['body']);
        }
    }
}
