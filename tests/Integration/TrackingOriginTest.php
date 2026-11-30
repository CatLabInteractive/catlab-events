<?php

namespace Tests\Integration;

use App\Models\Order;
use App\Models\User;
use Tests\Integration\Concerns\CreatesEventFixtures;

/**
 * A buyer who starts in an in-app browser (Instagram, Facebook, TikTok)
 * pays in a bank app and comes back in Safari or Chrome, which has none of
 * the analytics cookies. The order remembers the Matomo visitor and source
 * and the Google, Meta and Reddit cookies of the browser that made it, and
 * the thanks page hands them to the browser that opens it.
 */
class TrackingOriginTest extends IntegrationTestCase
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

    /** @return array|null what the page restores: `matomo` (tracker commands) and `cookies` */
    private function restored(string $html): ?array
    {
        if (!preg_match('/var trackingRestore = (\{.*?\});\n/s', $html, $match)) {
            return null;
        }
        return json_decode($match[1], true);
    }

    /** @return array the commands the page queues for the Matomo tracker */
    private function queuedCommands(string $html): array
    {
        return $this->restored($html)['matomo'] ?? [];
    }

    /** The cookies of a visitor who clicked a Google ad, with Meta and Reddit pixels on the site. */
    private function adCookies(string $client = '1234567890.1796049383'): string
    {
        return '_ga=GA1.1.' . $client . '; _ga_ABC123XYZ=GS2.1.s1796049383$o1$g1$t1796049400$j43$l0$h0; '
            . '_gcl_au=1.1.' . $client . '; _gcl_aw=GCL.1796049383.Cj0KCQiA-test_gclid; '
            . '_fbp=fb.1.1796049383000.' . $client . '; _fbc=fb.1.1796049383000.IwAR0test; '
            . '_rdt_uuid=1796049383000.' . md5($client) . '; '
            . 'laravel_session=secret; XSRF-TOKEN=secret; cookie-consent-tracking-allowed=true';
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
        ], $order->tracking_origin);
    }

    public function testAnOrderWithoutMatomoCookiesRemembersNothing()
    {
        list ($order) = $this->paidOrder(null);
        $this->assertNull($order->tracking_origin);

        $response = $this->get($this->thanksUrl($order))->assertStatus(200);
        $this->assertNull($this->restored($response->getContent()));
    }

    public function testTheOrderRemembersTheGoogleMetaAndRedditCookies()
    {
        list ($order) = $this->paidOrder($this->adCookies());

        // No Matomo visitor in this browser, and no cookie of the site itself.
        $this->assertSame([ 'cookies' ], array_keys($order->tracking_origin));
        $this->assertSame([
            '_ga' => 'GA1.1.1234567890.1796049383',
            '_ga_ABC123XYZ' => 'GS2.1.s1796049383$o1$g1$t1796049400$j43$l0$h0',
            '_gcl_au' => '1.1.1234567890.1796049383',
            '_gcl_aw' => 'GCL.1796049383.Cj0KCQiA-test_gclid',
            '_fbp' => 'fb.1.1796049383000.1234567890.1796049383',
            '_fbc' => 'fb.1.1796049383000.IwAR0test',
            '_rdt_uuid' => '1796049383000.' . md5('1234567890.1796049383'),
        ], $order->tracking_origin['cookies']);
    }

    public function testAnotherBrowserGetsTheAdCookiesOfTheBuyer()
    {
        list ($order) = $this->paidOrder($this->matomoCookies() . '; ' . $this->adCookies());

        // Safari has a Google Analytics client of its own.
        $response = $this->withHeader('Cookie', $this->adCookies('999.111'))
            ->get($this->thanksUrl($order))
            ->assertStatus(200);
        $html = $response->getContent();
        $restored = $this->restored($html);

        $this->assertSame($order->tracking_origin['cookies'], $restored['cookies']);
        $this->assertSame('GCL.1796049383.Cj0KCQiA-test_gclid', $restored['cookies']['_gcl_aw']);
        $this->assertSame([ 'setVisitorId', self::VISITOR ], $restored['matomo'][0]);

        $this->assertStringContainsString('document.cookie = pair', $html);
        $this->assertStringNotContainsString('laravel_session=secret', $html);
    }

    public function testTheSameGoogleClientIsTheSameBrowser()
    {
        list ($order) = $this->paidOrder($this->adCookies());

        // The session cookie of Google Analytics moved on since the order: not put back.
        $later = str_replace('$t1796049400', '$t1796049999', $this->adCookies());
        $response = $this->withHeader('Cookie', $later)->get($this->thanksUrl($order))->assertStatus(200);

        $this->assertNull($this->restored($response->getContent()));
    }

    public function testUnsafeAdCookieValuesAreNotKept()
    {
        list ($order) = $this->paidOrder('_ga=GA1.1.1.2; _gcl_aw=GCL.1.</script>; _fbc=a"b; _fbp=' . str_repeat('a', 600));

        $this->assertSame([ '_ga' => 'GA1.1.1.2' ], $order->tracking_origin['cookies']);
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
        $this->assertSame(self::VISITOR, $order->tracking_origin['visitor']);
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

        $this->assertNull($this->restored($response->getContent()));
        $response->assertDontSee('_paq', false);
    }

    public function testAVisitorWithoutASourceComesBackAsDirectEntry()
    {
        list ($order) = $this->paidOrder('_pk_id.27.1fff=' . self::VISITOR . '.1796049383.');

        $this->assertSame([ 'visitor' => self::VISITOR ], $order->tracking_origin);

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
        $this->assertNotNull($order->fresh()->tracking_origin);

        // Paid: the view that reports the order restores the visitor one last time.
        $this->catlabApi->orderStatus = 'ACCEPTED';
        $accepted = $this->get($this->thanksUrl($order))->assertStatus(200);
        $accepted->assertSee('order.confirmed', false);
        $this->assertSame([ 'setVisitorId', self::VISITOR ], $this->queuedCommands($accepted->getContent())[0]);
        $this->assertNull($order->fresh()->tracking_origin);

        $later = $this->get($this->thanksUrl($order))->assertStatus(200);
        $this->assertNull($this->restored($later->getContent()));
    }

    public function testCookieValuesCannotBreakOutOfTheScript()
    {
        list ($order) = $this->paidOrder($this->matomoCookies(
            self::VISITOR,
            [ '</script><script>alert(1)</script>', "'\"", 1796049383, 'javascript:alert(1)' ]
        ));

        // Not a web address: not kept.
        $this->assertArrayNotHasKey('referrer', $order->tracking_origin);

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
        $this->assertNull($order->tracking_origin);

        list ($order) = $this->paidOrder('_pk_id.27.1fff=' . self::VISITOR . '.1.; _pk_ref.27.1fff=%5Bbroken');
        $this->assertSame([ 'visitor' => self::VISITOR ], $order->tracking_origin);
    }
}
