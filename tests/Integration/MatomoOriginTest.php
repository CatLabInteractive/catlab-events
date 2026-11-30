<?php

namespace Tests\Integration;

use App\Models\Order;
use App\Models\User;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * A buyer who starts in an in-app browser (Instagram, Facebook, TikTok)
 * pays in a bank app and comes back in Safari or Chrome, which has none of
 * the Matomo cookies. The order remembers the Matomo visitor and source of
 * the browser that made it, and the thanks page hands them to the tracker
 * of the browser that opens it.
 */
class MatomoOriginTest extends IntegrationTestCase
{
    use CreatesEventFixtures;

    const VISITOR = '0b5528ff0b744cc7';

    /** The Matomo cookies of a visitor who came in on an `ig` campaign link. */
    private function matomoCookies(string $visitor = self::VISITOR, ?array $ref = null): string
    {
        $ref = $ref ?? [ 'test-ig', 'story', 1796049383, 'https://l.instagram.com/' ];

        return 'other=1; _pk_id.27.1fff=' . $visitor . '.1796049383.; _pk_ses.27.1fff=1; '
            . '_pk_ref.27.1fff=' . rawurlencode(json_encode($ref));
    }

    /** @return array [Order, User] a paid order, made in a browser that sent $cookieHeader */
    private function paidOrder(?string $cookieHeader): array
    {
        $event = $this->createEvent($this->createOrganisation());
        $category = $this->createTicketCategory($event, 15.0);
        $category->eventDates()->sync($event->eventDates->pluck('id'));
        $user = $this->createUser();

        $request = $this->actingAs($user);
        if ($cookieHeader !== null) {
            $request = $request->withHeader('Cookie', $cookieHeader);
        }
        $request->post("/events/{$event->id}/register/{$category->id}/process")->assertStatus(302);

        $order = Order::query()->orderBy('id', 'desc')->firstOrFail();

        // The other browser has no login and none of the cookies.
        $this->app['auth']->guard()->logout();
        $this->flushSession();
        $this->flushHeaders();

        return [ $order, $user ];
    }

    /** @return array the commands the page queues for the Matomo tracker */
    private function queuedCommands(string $html): array
    {
        if (!preg_match('/var matomoOrigin = (\[.*?\]);/s', $html, $match)) {
            return [];
        }
        return json_decode($match[1], true);
    }

    private function thanksUrl(Order $order): string
    {
        return "/orders/{$order->id}/thanks?sig=" . $order->thanksSignature();
    }

    public function testTheOrderRemembersTheMatomoVisitorAndSource()
    {
        list ($order) = $this->paidOrder($this->matomoCookies());

        $this->assertSame([
            'visitor' => self::VISITOR,
            'campaign' => 'test-ig',
            'keyword' => 'story',
            'referrer' => 'https://l.instagram.com/',
        ], $order->matomo_origin);
    }

    public function testAnOrderWithoutMatomoCookiesRemembersNothing()
    {
        list ($order) = $this->paidOrder(null);
        $this->assertNull($order->matomo_origin);

        $response = $this->get($this->thanksUrl($order))->assertStatus(200);
        $this->assertSame([], $this->queuedCommands($response->getContent()));
    }

    public function testTheGuestCheckoutRemembersTheVisitorToo()
    {
        $event = $this->createEvent($this->createOrganisation());
        $category = $this->createTicketCategory($event, 15.0);

        $this->withHeader('Cookie', $this->matomoCookies())
            ->post("/events/{$event->id}/register", [
                'category' => $category->id,
                'email' => 'guest@example.test',
            ])
            ->assertStatus(302);

        $order = Order::query()->orderBy('id', 'desc')->firstOrFail();
        $this->assertSame(self::VISITOR, $order->matomo_origin['visitor']);
    }

    public function testAnotherBrowserContinuesTheVisitorAndTheCampaign()
    {
        list ($order) = $this->paidOrder($this->matomoCookies());

        $response = $this->get($this->thanksUrl($order))->assertStatus(200);
        $html = $response->getContent();
        $commands = $this->queuedCommands($html);

        $this->assertSame([ 'setVisitorId', self::VISITOR ], $commands[0]);
        $this->assertSame([ 'setReferrerUrl', 'https://l.instagram.com/' ], $commands[1]);

        $this->assertSame('setCustomUrl', $commands[2][0]);
        $url = parse_url($commands[2][1]);
        parse_str($url['query'], $query);
        $this->assertSame("/orders/{$order->id}/thanks", $url['path']);
        $this->assertSame($order->thanksSignature(), $query['sig']);
        $this->assertSame('test-ig', $query['mtm_campaign']);
        $this->assertSame('story', $query['mtm_kwd']);
        $this->assertCount(3, $commands);

        // Queued before Google Tag Manager (which loads Matomo) starts.
        $this->assertLessThan(
            strpos($html, "addEventListener('DOMContentLoaded', function () {(function(w,d,s,l,i)"),
            strpos($html, '<script>window.dataLayer = window.dataLayer || [];</script>')
        );
        $this->assertStringContainsString('window._paq = window._paq || [];', $html);
    }

    public function testABrowserWithAnotherVisitorIsMovedToTheBuyersVisitor()
    {
        list ($order) = $this->paidOrder($this->matomoCookies());

        $response = $this->withHeader('Cookie', $this->matomoCookies('aaaaaaaaaaaaaaaa'))
            ->get($this->thanksUrl($order))
            ->assertStatus(200);

        $this->assertSame([ 'setVisitorId', self::VISITOR ], $this->queuedCommands($response->getContent())[0]);
    }

    public function testTheSameBrowserIsLeftAlone()
    {
        list ($order) = $this->paidOrder($this->matomoCookies());

        $response = $this->withHeader('Cookie', $this->matomoCookies())
            ->get($this->thanksUrl($order))
            ->assertStatus(200);

        $this->assertSame([], $this->queuedCommands($response->getContent()));
        $response->assertDontSee('_paq', false);
    }

    public function testAVisitorWithoutASourceComesBackAsDirectEntry()
    {
        list ($order) = $this->paidOrder('_pk_id.27.1fff=' . self::VISITOR . '.1796049383.');

        $this->assertSame([ 'visitor' => self::VISITOR ], $order->matomo_origin);

        $response = $this->get($this->thanksUrl($order))->assertStatus(200);

        // No referrer: the payment page must not become the source of the visit.
        $this->assertSame(
            [ [ 'setVisitorId', self::VISITOR ], [ 'setReferrerUrl', '' ] ],
            $this->queuedCommands($response->getContent())
        );
    }

    public function testTheVisitorIsForgottenOnceTheOrderIsReported()
    {
        list ($order) = $this->paidOrder($this->matomoCookies());

        // Payment still pending: the visitor is restored and kept for the next view.
        $pending = $this->get($this->thanksUrl($order))->assertStatus(200);
        $this->assertNotEmpty($this->queuedCommands($pending->getContent()));
        $this->assertNotNull($order->fresh()->matomo_origin);

        // Paid: the view that reports the order restores the visitor one last time.
        $this->catlabApi->orderStatus = 'ACCEPTED';
        $accepted = $this->get($this->thanksUrl($order))->assertStatus(200);
        $accepted->assertSee('order.confirmed', false);
        $this->assertSame([ 'setVisitorId', self::VISITOR ], $this->queuedCommands($accepted->getContent())[0]);
        $this->assertNull($order->fresh()->matomo_origin);

        $later = $this->get($this->thanksUrl($order))->assertStatus(200);
        $this->assertSame([], $this->queuedCommands($later->getContent()));
    }

    public function testCookieValuesCannotBreakOutOfTheScript()
    {
        list ($order) = $this->paidOrder($this->matomoCookies(
            self::VISITOR,
            [ '</script><script>alert(1)</script>', "'\"", 1796049383, 'javascript:alert(1)' ]
        ));

        // Not a web address: not kept.
        $this->assertArrayNotHasKey('referrer', $order->matomo_origin);

        $html = $this->get($this->thanksUrl($order))->assertStatus(200)->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('javascript:alert', $html);

        $commands = $this->queuedCommands($html);
        parse_str(parse_url($commands[2][1], PHP_URL_QUERY), $query);
        $this->assertSame('</script><script>alert(1)</script>', $query['mtm_campaign']);
    }

    public function testBrokenCookiesAreIgnored()
    {
        list ($order) = $this->paidOrder('_pk_id.27.1fff=not-a-visitor.1; _pk_ref.27.1fff=%5Bbroken');
        $this->assertNull($order->matomo_origin);

        list ($order) = $this->paidOrder('_pk_id.27.1fff=' . self::VISITOR . '.1.; _pk_ref.27.1fff=%5Bbroken');
        $this->assertSame([ 'visitor' => self::VISITOR ], $order->matomo_origin);
    }
}
