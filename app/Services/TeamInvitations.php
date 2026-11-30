<?php

namespace App\Services;

use App\Exceptions\Groups\InvitationException;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The rules and the mail for inviting someone to a team. An open invitation
 * is a GroupMember row without a user.
 */
class TeamInvitations
{
    /**
     * Keeps a team from being used to mail strangers in bulk.
     */
    const MAX_OPEN = 10;

    /**
     * Refuse an address that is already invited or already a member, and
     * refuse a new invitation when the team has too many open ones.
     * @param Group $group
     * @param string $email
     * @throws InvitationException
     */
    public function guard(Group $group, string $email): void
    {
        $email = $this->normalize($email);

        $open = $this->openInvitations($group);
        $members = GroupMember::where('group_id', $group->id)
            ->whereNotNull('user_id')
            ->with('user')
            ->get();

        $known = $open->pluck('email')
            ->merge($members->map(function (GroupMember $member) {
                return $member->user ? $member->user->email : null;
            }))
            ->filter()
            ->map(function ($known) {
                return $this->normalize($known);
            });

        if ($known->contains($email)) {
            throw InvitationException::make(InvitationException::DUPLICATE);
        }

        if ($open->count() >= self::MAX_OPEN) {
            throw InvitationException::make(InvitationException::LIMIT);
        }
    }

    /**
     * Mail the invitation through accounts. That service rate-limits mail per
     * user (20/h) and answers 429; a timeout or outage surfaces as another
     * GuzzleException. Callers run this inside a transaction, so the
     * exception rolls the invitation back and the inviter can try again.
     * @param GroupMember $invitation
     * @param User $inviter
     * @throws InvitationException
     */
    public function send(GroupMember $invitation, User $inviter): void
    {
        $apiClient = app(CatLabApiClientFactory::class)->forUser($inviter);
        $organisation = organisation();

        $mail = app(EmailTemplates::class)->render(
            $organisation,
            EmailTemplates::GROUP_INVITE,
            [
                'from' => $inviter,
                'group' => $invitation->group,
                'invitation' => $invitation,
                'orders' => $this->upcomingOrders($invitation->group),
                'inviteUrl' => action('GroupController@acceptInvitation', [ $invitation->id, $invitation->token ])
            ]
        );

        try {
            $apiClient->sendEmail(
                $mail['subject'],
                $mail['body'],
                $invitation->email,
                mailFromName($organisation)
            );
        } catch (GuzzleException $e) {
            $rateLimited = $e instanceof BadResponseException
                && $e->getResponse()->getStatusCode() === 429;

            \Log::warning('Group invitation mail could not be sent', [
                'group' => $invitation->group_id,
                'rateLimited' => $rateLimited,
                'error' => $e->getMessage()
            ]);

            throw InvitationException::make(
                $rateLimited ? InvitationException::RATE_LIMITED : InvitationException::MAIL_FAILED,
                $e
            );
        }
    }

    /**
     * @param Group $group
     * @param User $inviter
     * @param string $name
     * @param string $email
     * @return GroupMember
     * @throws InvitationException
     */
    public function invite(Group $group, User $inviter, string $name, string $email): GroupMember
    {
        return \DB::transaction(function () use ($group, $inviter, $name, $email) {
            $this->guard($group, $email);

            $invitation = new GroupMember();
            $invitation->group()->associate($group);
            $invitation->name = $name;
            $invitation->email = trim($email);
            $invitation->role = \App\Enum\GroupMemberRoles::MEMBER;
            $invitation->token = Str::random(12);
            $invitation->save();

            $this->send($invitation, $inviter);

            return $invitation;
        });
    }

    /**
     * @param GroupMember $invitation
     */
    public function withdraw(GroupMember $invitation): void
    {
        if ($invitation->user_id !== null) {
            throw new \LogicException('Only an open invitation can be withdrawn.');
        }

        $invitation->delete();
    }

    /**
     * @param Group $group
     * @return Collection
     */
    public function openInvitations(Group $group): Collection
    {
        return GroupMember::where('group_id', $group->id)
            ->whereNull('user_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Accepted orders of the team for events that have not finished yet,
     * soonest first.
     * @param Group $group
     * @return Collection
     */
    public function upcomingOrders(Group $group): Collection
    {
        return $group->orders()
            ->accepted()
            ->with('event.eventDates')
            ->get()
            ->filter(function (Order $order) {
                return $order->event
                    && $order->event->startDate
                    && !$order->event->isFinished();
            })
            ->sortBy(function (Order $order) {
                return $order->event->startDate->getTimestamp();
            })
            ->values();
    }

    /**
     * @param string $email
     * @return string
     */
    private function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
