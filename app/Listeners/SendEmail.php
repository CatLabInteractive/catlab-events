<?php

namespace App\Listeners;

use App\Models\Event;
use App\Models\Group;
use App\Models\Order;
use App\Models\User;
use App\Services\EmailLayouts;
use App\Services\EmailTemplates;
use App\Services\OrderCalendar;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Class SendEmail
 * @package App\Listeners
 */
abstract class SendEmail
{
    /**
     * @param Order $order
     * @param Event $event
     * @param User|null $user
     * @param string|null $email overrides the user's address; guest orders have
     *   no user and are mailed at the address the admin entered instead.
     */
    public function sendConfirmationEmail(Order $order, Event $event, ?User $user, $email = null, ?string $appendHtml = null)
    {
        $recipient = $email ?: ($user ? $user->email : null);
        if (empty($recipient)) {
            return;
        }

        /** @var Group $group */
        $group = $order->group;

        $attributes = [
            'order' => $order,
            'from' => \Auth::getUser(),
            'event' => $event,
            'group' => $group,
            'ticketCategory' => $order->ticketCategory
        ];

        // render() picks the event's own mail when it has one.
        $mail = app(EmailTemplates::class)->render(
            $event->organisation,
            $order->play_link ? EmailTemplates::CONFIRMATION_PLAY_LINK : EmailTemplates::CONFIRMATION,
            $attributes,
            null,
            null,
            $appendHtml
        );

        $sender = $this->getSender($user, $order);
        if (!$sender) {
            return;
        }

        $apiClient = app(\App\Services\CatLabApiClientFactory::class)->forUser($sender);

        $attachments = $this->getCalendarAttachments($order);

        // Sent with the product's client credentials (laravel-catlab-accounts
        // >= 4.1, accounts issue #99), so a member whose accounts token has
        // long expired still gets the mail.
        try {
            try {
                $apiClient->sendEmail(
                    $mail['subject'],
                    $mail['body'],
                    $recipient,
                    mailFromName($event->organisation),
                    $attachments
                );
            } catch (ClientException $e) {
                // Accounts may refuse the file itself (size, type). The
                // buyer still needs the confirmation, so send it again
                // without. Any other answer, like a 429, is not retried.
                if (empty($attachments) || $e->getResponse()->getStatusCode() !== 400) {
                    throw $e;
                }

                \Log::warning('Accounts refused the calendar attachment, sending the mail without it', [
                    'order' => $order->id,
                    'body' => (string)$e->getResponse()->getBody()
                ]);

                $apiClient->sendEmail(
                    $mail['subject'],
                    $mail['body'],
                    $recipient,
                    mailFromName($event->organisation),
                    []
                );
            }
        } catch (GuzzleException $e) {
            \Log::error($e);
        }
    }

    /**
     * The calendar file for the confirmation mail. A failure here must never
     * stop the mail, so it is logged and the mail goes out without the file.
     *
     * @param Order $order
     * @return array
     */
    private function getCalendarAttachments(Order $order): array
    {
        try {
            return app(OrderCalendar::class)->attachments($order);
        } catch (\Throwable $e) {
            \Log::error($e);
            return [];
        }
    }

    /**
     * A ticket came free and an admin invited someone off the waiting list.
     *
     * Sent as the recipient (like sendConfirmationEmail) rather than as the
     * admin: accounts rate-limits mail per user, so a mass invite spreads
     * across each invitee's own quota instead of burning the admin's.
     *
     * @param Event $event
     * @param User $user
     * @param string $url
     * @param string|null $subject edited by an admin, null for the default
     * @param string|null $content edited by an admin, null for the default template
     * @return bool whether the mail actually went out
     */
    public function sendWaitingListInvitationEmail(
        Event $event,
        User $user,
        string $url,
        ?string $subject = null,
        ?string $content = null
    ) {
        if (empty($user->email)) {
            return false;
        }

        $mail = app(EmailTemplates::class)->render(
            $event->organisation,
            EmailTemplates::WAITING_LIST_INVITATION,
            \App\Events\InvitedFromWaitingList::getMailAttributes($event, $user, $url)
        );

        if ($content !== null) {
            // The admin edited only the text: it still goes out in the layout.
            $mail['body'] = app(EmailLayouts::class)->wrap($event->organisation, $content);
        }

        $apiClient = app(\App\Services\CatLabApiClientFactory::class)->forUser($user);

        try {
            $apiClient->sendEmail(
                $subject ?: $mail['subject'],
                $mail['body'],
                $user->email,
                mailFromName($event->organisation)
            );
        } catch (GuzzleException $e) {
            \Log::warning('Waiting list invitation mail could not be sent', [
                'event' => $event->id,
                'user' => $user->id,
                'error' => $e->getMessage()
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param Order $order
     * @param User|null $user
     * @param string|null $email set for guest orders, which have no user
     */
    public function sendCancellationEmail(Order $order, ?User $user, $email = null)
    {
        /** @var Group $group */
        $group = $order->group;

        if ($email === null) {
            if (!$user || empty($user->email)) {
                return;
            }

            // Historically sent to the buyer's address, not the member's.
            $email = $order->user ? $order->user->email : $user->email;
        }

        $attributes = [
            'from' => \Auth::getUser(),
            'event' => $order->event,
            'group' => $group
        ];

        $mail = app(EmailTemplates::class)->render(
            $order->event->organisation,
            EmailTemplates::CANCELLATION,
            $attributes
        );

        $sender = $this->getSender($order->user, $order);
        if (!$sender) {
            return;
        }

        $apiClient = app(\App\Services\CatLabApiClientFactory::class)->forUser($sender);

        try {
            $apiClient->sendEmail(
                $mail['subject'],
                $mail['body'],
                $email,
                mailFromName($order->event->organisation)
            );
        } catch (GuzzleException $e) {
            \Log::error($e);
        }
    }

    /**
     * The accounts user a ticket mail is sent as. Accounts' mail route is
     * users/{id}/mail (product credentials, but always on behalf of a user,
     * who becomes the reply-to), so a mail without any user cannot go out.
     *
     * Guest orders have no user: they are mailed on behalf of the admin who
     * is registering or cancelling the guest, which also makes the admin the
     * reply-to address.
     *
     * @param User|null $user
     * @param Order $order
     * @return User|null
     */
    protected function getSender(?User $user, Order $order)
    {
        $sender = $user ?: \Auth::getUser();

        if (!$sender) {
            \Log::warning('Ticket mail not sent: no accounts user to send it as', [
                'order' => $order->id
            ]);
            return null;
        }

        return $sender;
    }
}
