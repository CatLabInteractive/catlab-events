<?php
/**
 * CatLab Events - Event ticketing system
 * Copyright (C) 2017 Thijs Van der Schaeghe
 * CatLab Interactive bvba, Gent, Belgium
 * http://www.catlab.eu/
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace App\Models;

use App\Events\OrderCancelled;
use App\Events\OrderConfirmed;
use App\Tools\TicketPriceCalculator;
use CatLab\Eukles\Client\Interfaces\EuklesModel;
use GuzzleHttp\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Class Order
 * @package App\Models
 */
class Order extends \CatLab\Charon\Laravel\Database\Model implements EuklesModel
{
    use SoftDeletes;

    const STATE_PENDING = 'PENDING';
    const STATE_ACCEPTED = 'ACCEPTED';
    const STATE_CANCELLED = 'CANCELLED';
    const STATE_REFUNDED = 'REFUNDED';

    /**
     * Accounts stores an order's notify URL once, at creation, and GETs it
     * fire-and-forget on every status change (refunds included). Orders
     * created before the callback carried a signature (security audit
     * 2026-08-27, deployed from master on that date) still call
     * orders/{id}/sync unsigned; a 403 there silently loses the refund.
     * Those orders are grandfathered until their event has finished.
     * Must be >= the production deploy date of the signed callback.
     */
    const UNSIGNED_SYNC_FOR_ORDERS_CREATED_BEFORE = '2026-08-28 00:00:00';

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function ticketCategory()
    {
        return $this->belongsTo(TicketCategory::class);
    }

    /**
     * Change the state of an order.
     * @param $state
     * @param bool $forceTrigger
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function changeState($state, $forceTrigger = false)
    {
        if ($this->state === $state && !$forceTrigger) {
            return;
        }

        $oldState = $this->state;

        $this->state = $state;
        $this->save();

        if ($state === self::STATE_ACCEPTED) {
            $this->onConfirmation();
        } elseif (
            $state === self::STATE_CANCELLED ||
            $state === self::STATE_REFUNDED
        ) {
            $this->onCancellation($oldState === self::STATE_ACCEPTED);
        }
    }

    /**
     * Is pending?
     * @return bool
     */
    public function isPending()
    {
        return $this->state === self::STATE_PENDING;
    }

    /**
     * Is accepted?
     * @return bool
     */
    public function isAccepted()
    {
        return $this->state === self::STATE_ACCEPTED;
    }

    /**
     * Registered by an admin for a guest without an account.
     * @return bool
     */
    public function isGuest()
    {
        return (bool) $this->is_guest;
    }

    /**
     * Who this order is for: the team, the guest, or the buyer.
     * @return string|null
     */
    public function getAttendeeName()
    {
        if ($this->group) {
            return $this->group->name;
        }

        if ($this->isGuest()) {
            return $this->guest_name;
        }

        return $this->user ? $this->user->getDisplayName() : null;
    }

    /**
     * Is canceled?
     * @return bool
     */
    public function isCancelled()
    {
        return $this->state === self::STATE_CANCELLED ||
            $this->state === self::STATE_REFUNDED;
    }

    /**
     * @return string
     */
    public function getPayUrl()
    {
        // Return URL = the thanks page. It is frequently opened on ANOTHER
        // device (QR code scanned to pay on a phone), so it cannot rely on
        // the buyer's session; it carries a per-order signature instead.
        $return = $this->getThanksUrl();

        if (Str::startsWith(Str::lower($this->pay_url), 'http')) {
            return $this->pay_url . '?return=' . urlencode($return);
        } else {
            return \Config::get('services.catlab.url') . $this->pay_url . '?return=' . urlencode($return);
        }
    }

    /**
     * Per-order, per-purpose HMAC (keyed with APP_KEY) for the URLs that
     * cannot rely on a session: accounts' sync callback and the payment
     * return URL (security audit 2026-08-27: both were open to anyone who
     * could guess an order id).
     *
     * @param string $purpose
     * @return string
     */
    private function signature(string $purpose): string
    {
        return hash_hmac('sha256', 'order-' . $purpose . ':' . $this->id, (string)config('app.key'));
    }

    private function verifySignature(string $purpose, ?string $signature): bool
    {
        return is_string($signature) && strlen($signature) === 64 && hash_equals($this->signature($purpose), $signature);
    }

    /** Gates orders/{id}/sync, accounts' notify callback (no session possible). */
    public function syncSignature(): string
    {
        return $this->signature('sync');
    }

    public function verifySyncSignature(?string $signature): bool
    {
        return $this->verifySignature('sync', $signature);
    }

    /**
     * May accounts' notify callback hit orders/{id}/sync without a signature?
     * Only for orders whose stored notify URL predates the signature (see
     * UNSIGNED_SYNC_FOR_ORDERS_CREATED_BEFORE), and only while the event is
     * still upcoming: once it has finished there is nothing left to sync.
     */
    public function acceptsUnsignedSync(): bool
    {
        if (!$this->created_at || $this->created_at >= new Carbon(self::UNSIGNED_SYNC_FOR_ORDERS_CREATED_BEFORE)) {
            return false;
        }

        return $this->event && !$this->event->isFinished();
    }

    /** Gates events/{event}/thanks, the payment return URL (often opened on another device). */
    public function thanksSignature(): string
    {
        return $this->signature('thanks');
    }

    public function verifyThanksSignature(?string $signature): bool
    {
        return $this->verifySignature('thanks', $signature);
    }

    /**
     * The signed thanks / return URL.
     *
     * @return string
     */
    public function getThanksUrl(): string
    {
        return action('OrderController@thanks', [
            $this->event_id,
            'order' => $this->id,
            'sig' => $this->thanksSignature()
        ]);
    }

    /**
     * @param bool $forceTrigger
     */
    public function synchronize($forceTrigger = false)
    {
        // No catlab id? Order was not registered succesfully, so cancel it now.
        // Only applies to orders still pending payment: accepted orders (free
        // tickets never get a catlab order id) must not be touched.
        if (!$this->catlab_order_id) {
            if ($this->isPending()) {
                $this->changeState(self::STATE_CANCELLED);
            }
            return;
        }

        $catlabOrder = $this->getOrderData();
        $status = $catlabOrder['status'];

        // The column is `state` (`status` never existed on this model: the
        // guard below was dead and a cancelled order could flip back to
        // pending -- security audit 2026-08-27).
        if ($this->state !== $status || $forceTrigger) {
            // Don't go from "canceled" to "pending"...
            if (
                $this->state === Order::STATE_CANCELLED &&
                $status === Order::STATE_PENDING
            ) {
                // don't do anything!
            } else {
                $this->changeState($status, $forceTrigger);
            }
        }
    }

    /**
     * @param bool $expanded
     * @return mixed[]
     */
    public function getOrderData($expanded = false)
    {
        if (!$this->catlab_order_id) {
            return null;
        }

        $factory = app(\App\Services\CatLabApiClientFactory::class);
        $client = $factory->forUser($expanded ? $this->user : null);

        return $client->getOrder($this->catlab_order_id, $expanded);
    }

    /**
     *
     */
    public function onConfirmation()
    {
        // Fetch anything that we might need.
        $this->fetchPlayUrl();

        event(new OrderConfirmed($this));
    }

    /**
     * @param boolean $wasAccepted
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function onCancellation($wasAccepted = false)
    {
        // Cancel the sale in uitdb (if available)
        // Always do this, even if the order was never confirmed.
        $uitPasService = \UitDb::getUitPasService();
        if ($uitPasService) {
            $uitPasService->registerOrderCancel($this);
        }

        event(new OrderCancelled($this, $wasAccepted));
    }

    /**
     * @param $query
     * @return Builder
     */
    public function scopeAccepted($query)
    {
        return $query->where('state', '=', Order::STATE_ACCEPTED);
    }

    /**
     * @param $query
     * @return Builder
     */
    public function scopePending($query)
    {
        return $query->where('state', '=', Order::STATE_PENDING);
    }

    /**
     * @param $query
     * @param $accessToken
     * @return Builder
     */
    public function scopeWaitingListAccessToken($query, $accessToken)
    {
        return $query->where('waiting_list_access_token', '=', $accessToken);
    }

    /**
     * @return array[]
     */
    public function getEuklesId()
    {
        return $this->id;
    }

    /**
     * @return array[]
     */
    public function getEuklesAttributes()
    {
        // Free tickets and guest registrations never get an accounts order.
        $data = $this->getOrderData(true) ?: [];

        return [
            'reference' => isset($data['reference']) ? $data['reference'] : null,
            'price' => isset($data['price']) ? $data['price'] : 0,
            'domain' => isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '',
            'receipt' => isset($data['receipt']) ? $data['receipt'] : null,
            'playLink' => $this->play_link
        ];
    }

    /**
     * @return string
     */
    public function getEuklesType()
    {
        return 'order';
    }

    /**
     * @param float $tariff
     * @param string $saleId
     */
    public function setUiTPASTariff(float $tariff, string $saleId)
    {
        $this->subsidised_tariff = $tariff;
        $this->uitpas_sale_id = $saleId;
    }

    /**
     * @return TicketPriceCalculator
     */
    public function getTicketPriceCalculator()
    {
        $priceCalculator = new TicketPriceCalculator($this->ticketCategory);
        if ($this->subsidised_tariff) {
            $priceCalculator->applySubsidisedTariff($this->subsidised_tariff);
        }
        return $priceCalculator;
    }

    /**
     * When a paid at-home quiz only opens on a later date, that date. The
     * play link is held back until then (the thanks page and my tickets say
     * "speelbaar vanaf" instead).
     *
     * @return Carbon|null
     */
    public function getPlayableFrom()
    {
        if (!$this->play_link || !$this->ticketCategory) {
            return null;
        }

        $firstStart = $this->ticketCategory->eventDates
            ->pluck('startDate')
            ->filter()
            ->sort()
            ->first();

        return $firstStart && $firstStart->isFuture() ? Carbon::instance($firstStart) : null;
    }

    /**
     * The link to play a QuizWitz campaign game, when the buyer may use it
     * now: the order is paid and the quiz is open.
     *
     * @return string|null
     */
    public function getAvailablePlayLink()
    {
        if (!$this->isAccepted() || !$this->play_link || $this->getPlayableFrom()) {
            return null;
        }

        return $this->play_link;
    }

    /**
     * A paid campaign order whose play link never arrived (QuizWitz was down
     * at confirmation): try once more, so the buyer can recover it.
     */
    public function fetchMissingPlayUrl()
    {
        if (!$this->isAccepted() || $this->play_link) {
            return;
        }

        $event = $this->ticketCategory ? $this->ticketCategory->event : null;
        if (!$event || !$event->campaign_id) {
            return;
        }

        try {
            $this->fetchPlayUrl();
        } catch (\Throwable $e) {
            \Log::warning('Could not fetch the play link of order ' . $this->id . ': ' . $e->getMessage());
        }
    }

    /**
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function fetchPlayUrl()
    {
        /** @var TicketCategory $ticketCategory */
        $ticketCategory = $this->ticketCategory;

        /** @var Event $event */
        $event = $ticketCategory->event;

        if (!$event->campaign_id) {
            return;
        }

        $maxPlayers = null;
        if ($ticketCategory->max_players) {
            $maxPlayers = $ticketCategory->max_players;
        }

        $url = config('services.quizwitz.url');
        $url .= '/campaigns/' . $event->campaign_id . '/campaign-links';
        $url .= '?output=json&client=' . urlencode(config('services.quizwitz.apiClient'));

        $client = new Client();
        $response = $client->post($url, [ 'form_params' => [ 'maxPlayers'  => $maxPlayers ] ]);

        $data = json_decode($response->getBody(), true);
        $playLink = $data['campaignLink']['url'];

        $additionalParameter = [
            'lang' => 'nl'
        ];

        if (Str::contains($playLink, '?')) {
            $playLink .= '&';
        } else {
            $playLink .= '?';
        }

        $playLink .= http_build_query($additionalParameter);

        $this->play_link = $playLink;
        $this->save();
    }
}
