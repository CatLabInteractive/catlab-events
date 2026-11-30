<?php

namespace App\Http\Controllers;

use App\Exceptions\Groups\InvitationException;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\User;
use App\Services\TeamInvitations;
use Illuminate\Http\Request;

/**
 * Invite teammates from the thanks page. The page is also opened with the
 * signed URL only (the buyer paid on another device), so these routes sit
 * outside the login group and follow the same access rule as the page.
 */
class OrderInvitationController extends Controller
{
    /**
     * @param Request $request
     * @param int $orderId
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request, $orderId)
    {
        $order = $this->orderForTeamActions($request, $orderId);
        $service = app(TeamInvitations::class);
        $inviter = $this->inviter($order);
        $mask = !\Gate::allows('view', $order);

        $rows = $request->input('members');
        $rows = is_array($rows) ? array_slice($rows, 0, TeamInvitations::MAX_OPEN) : [];

        $sent = [];
        $failed = [];
        $stopMessage = null;

        foreach ($rows as $row) {
            $name = is_array($row) && is_string($row['name'] ?? null) ? trim($row['name']) : '';
            $email = is_array($row) && is_string($row['email'] ?? null) ? trim($row['email']) : '';

            if ($name === '' && $email === '') {
                continue;
            }

            $shown = $mask ? OrderController::maskEmail($email) : $email;

            // The mail limit applies to the inviter, so trying the other rows is pointless.
            if ($stopMessage !== null) {
                $failed[] = [ 'name' => $name, 'email' => $shown, 'message' => $stopMessage ];
                continue;
            }

            if ($name === '' || mb_strlen($name) > 255) {
                $failed[] = [ 'name' => $name, 'email' => $shown, 'message' => 'Vul een naam in (hoogstens 255 tekens).' ];
                continue;
            }

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failed[] = [ 'name' => $name, 'email' => $shown, 'message' => 'Dit is geen geldig e-mailadres.' ];
                continue;
            }

            try {
                $service->invite($order->group, $inviter, $name, $email);
                $sent[] = $shown;
            } catch (InvitationException $e) {
                $failed[] = [ 'name' => $name, 'email' => $shown, 'message' => $e->userMessage() ];
                if ($e->reason === InvitationException::RATE_LIMITED) {
                    $stopMessage = $e->userMessage();
                }
            }
        }

        return redirect($order->getInviteUrl())->with('invitationResults', [
            'sent' => $sent,
            'failed' => $failed,
        ]);
    }

    /**
     * @param Request $request
     * @param int $orderId
     * @param int $invitationId
     * @return \Illuminate\Http\RedirectResponse
     */
    public function withdraw(Request $request, $orderId, $invitationId)
    {
        $order = $this->orderForTeamActions($request, $orderId);

        // Scoped to the order's team: an id from another team must not match.
        $invitation = GroupMember::where('id', $invitationId)
            ->where('group_id', $order->group_id)
            ->whereNull('user_id')
            ->firstOrFail();

        app(TeamInvitations::class)->withdraw($invitation);

        return redirect($order->getInviteUrl());
    }

    /**
     * The accepted order of a team, for someone who may see its thanks page.
     * @param Request $request
     * @param int $orderId
     * @return Order
     */
    private function orderForTeamActions(Request $request, $orderId): Order
    {
        /** @var Order $order */
        $order = Order::findOrFail($orderId);

        $signature = $request->input('sig');
        abort_unless(
            \Gate::allows('view', $order) || $order->verifyThanksSignature(is_string($signature) ? $signature : null),
            403
        );
        abort_unless($order->canInviteTeammates(), 404);

        return $order;
    }

    /**
     * A logged-in user who may view the order invites as themselves; anyone
     * else (the signed URL) invites on behalf of the buyer.
     * @param Order $order
     * @return User
     */
    private function inviter(Order $order): User
    {
        if (\Auth::user() && \Gate::allows('view', $order)) {
            return \Auth::user();
        }

        return $order->user;
    }
}
