<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Class TrackingOrigin
 *
 * Carries a buyer's analytics identity from the browser that made an order
 * to the browser that opens its thanks page.
 *
 * A buyer who starts in an in-app browser (Instagram, Facebook, TikTok) pays
 * in a bank app, which opens the return URL in Safari or Chrome. That browser
 * has none of the analytics cookies. Without this, Matomo counts a new
 * visitor and the order loses its campaign, and Google Ads, Meta and Reddit
 * cannot match the order to the ad click.
 *
 * The link decoration of the trackers themselves (Matomo's `pk_vid`,
 * Google's `_gl`) does not help: both are tied to one browser.
 *
 * All trackers are loaded by Google Tag Manager (layouts/blocks/gtag). This
 * class reads their cookies and the thanks page puts them back before the
 * container loads, so the container needs no change.
 *
 * @package App\Services
 */
class TrackingOrigin
{
    /** Matomo's cookies: `_pk_id.<site>.<hash>` (the visitor) and `_pk_ref.<site>.<hash>` (the source). */
    const MATOMO_VISITOR_COOKIE = '_pk_id.';
    const MATOMO_SOURCE_COOKIE = '_pk_ref.';

    /**
     * The cookies that are copied to the other browser as they are:
     * - `_ga`, `_ga_<id>`: the Google Analytics client and its session (which holds the source)
     * - `_gcl_*`, `_gac_*`: the Google Ads click (conversion linker)
     * - `_fbp`, `_fbc`: the Meta browser and click
     * - `_rdt_uuid`, `_rdt_cid`: the Reddit browser and click
     */
    const COPIED_COOKIES = '/^(_ga|_ga_[A-Za-z0-9]+|_gcl_[a-z]{2}|_gac_[A-Za-z0-9_-]+|_fbp|_fbc|_rdt_uuid|_rdt_cid)$/';

    /** A browser that has one of these with the same value is the browser that made the order. */
    const IDENTITY_COOKIES = [ '_ga', '_gcl_au', '_fbp', '_rdt_uuid' ];

    /** Nothing that can end a cookie or a script. */
    const COOKIE_VALUE = '/^[A-Za-z0-9._$~*!%-]{1,512}$/';

    const MAX_COOKIES = 16;
    const MAX_NAME_LENGTH = 255;
    const MAX_URL_LENGTH = 1024;

    /**
     * What the trackers know about the browser that sends this request.
     *
     * @param Request $request
     * @return array|null any of: `visitor` (Matomo), `campaign`, `keyword`, `referrer` (its source)
     *  and `cookies` (name => value); null for a browser without any of them
     */
    public static function fromRequest(Request $request): ?array
    {
        $cookies = self::cookies($request);

        $origin = self::matomo($cookies);

        $copied = [];
        foreach ($cookies as $name => $value) {
            if (
                count($copied) < self::MAX_COOKIES
                && preg_match(self::COPIED_COOKIES, $name)
                && preg_match(self::COOKIE_VALUE, $value)
            ) {
                $copied[$name] = $value;
            }
        }

        if ($copied) {
            $origin['cookies'] = $copied;
        }

        return $origin ?: null;
    }

    /**
     * What the thanks page must do to make the browser of this request go on
     * as the browser of $origin. Null when it is that browser, so a buyer
     * who stays in one browser keeps the cookies as they are.
     *
     * @param array|null $origin as returned by fromRequest()
     * @param Request $request
     * @return array|null `matomo`: commands for the Matomo tracker (`_paq.push(...)`),
     *  `cookies`: name => value to set
     */
    public static function restore(?array $origin, Request $request): ?array
    {
        if (!$origin) {
            return null;
        }

        $current = self::fromRequest($request) ?: [];
        if (self::isSameBrowser($origin, $current)) {
            return null;
        }

        $cookies = [];
        foreach ((array)($origin['cookies'] ?? []) as $name => $value) {
            // Checked again: the values come back from the database.
            if (
                is_string($value)
                && preg_match(self::COPIED_COOKIES, (string)$name)
                && preg_match(self::COOKIE_VALUE, $value)
            ) {
                $cookies[$name] = $value;
            }
        }

        $restore = [
            'matomo' => self::matomoCommands($origin, $request),
            'cookies' => $cookies
        ];

        return $restore['matomo'] || $restore['cookies'] ? $restore : null;
    }

    /**
     * @param array $origin
     * @param array $current
     * @return bool
     */
    private static function isSameBrowser(array $origin, array $current): bool
    {
        if (isset($origin['visitor'], $current['visitor']) && $origin['visitor'] === $current['visitor']) {
            return true;
        }

        foreach (self::IDENTITY_COOKIES as $name) {
            if (
                isset($origin['cookies'][$name], $current['cookies'][$name])
                && $origin['cookies'][$name] === $current['cookies'][$name]
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array $cookies
     * @return array `visitor`, and `campaign`, `keyword` and `referrer` when there are any;
     *  empty without a Matomo visitor
     */
    private static function matomo(array $cookies): array
    {
        foreach ($cookies as $name => $value) {
            if (strpos($name, self::MATOMO_VISITOR_COOKIE) !== 0) {
                continue;
            }

            $visitor = self::visitorId(explode('.', rawurldecode($value))[0]);
            if (!$visitor) {
                continue;
            }

            // The source cookie of the same site and cookie domain.
            $source = $cookies[self::MATOMO_SOURCE_COOKIE . substr($name, strlen(self::MATOMO_VISITOR_COOKIE))] ?? null;

            return array_merge([ 'visitor' => $visitor ], self::matomoSource($source));
        }

        return [];
    }

    /**
     * @param array $origin
     * @param Request $request
     * @return array
     */
    private static function matomoCommands(array $origin, Request $request): array
    {
        $visitor = self::visitorId($origin['visitor'] ?? null);
        if (!$visitor) {
            return [];
        }

        $commands = [
            [ 'setVisitorId', $visitor ],
            // The page before this one is the payment page, which is not
            // where the buyer came from. An empty referrer is a direct entry.
            [ 'setReferrerUrl', (string)($origin['referrer'] ?? '') ],
        ];

        // The tracker reads a campaign from the page URL only: give it the
        // URL the buyer would have had with the campaign still on it. Matomo
        // strips the campaign parameters from the page URL it reports.
        $campaign = array_filter([
            'mtm_campaign' => (string)($origin['campaign'] ?? ''),
            'mtm_kwd' => (string)($origin['keyword'] ?? ''),
        ], 'strlen');

        if (isset($campaign['mtm_campaign'])) {
            $commands[] = [ 'setCustomUrl', $request->fullUrlWithQuery($campaign) ];
        }

        return $commands;
    }

    /**
     * @param mixed $value
     * @return string|null 16 hexadecimal characters, or null when $value is not a visitor id
     */
    private static function visitorId($value): ?string
    {
        if (!is_string($value) || !preg_match('/^[0-9a-fA-F]{16}$/', $value)) {
            return null;
        }
        return strtolower($value);
    }

    /**
     * The source cookie holds JSON: [ campaign, keyword, timestamp, referrer URL ].
     *
     * @param string|null $cookie
     * @return array
     */
    private static function matomoSource(?string $cookie): array
    {
        $values = $cookie === null ? null : json_decode(rawurldecode($cookie), true);
        if (!is_array($values)) {
            return [];
        }

        $source = [];

        foreach ([ 'campaign' => 0, 'keyword' => 1 ] as $key => $index) {
            $value = $values[$index] ?? null;
            if (is_string($value) && $value !== '' && mb_strlen($value) <= self::MAX_NAME_LENGTH) {
                $source[$key] = $value;
            }
        }

        $referrer = $values[3] ?? null;
        if (
            is_string($referrer)
            && strlen($referrer) <= self::MAX_URL_LENGTH
            && preg_match('#^https?://#i', $referrer)
        ) {
            $source['referrer'] = $referrer;
        }

        return $source;
    }

    /**
     * The cookies as the browser sent them, not decoded. Not
     * $request->cookie(): the EncryptCookies middleware empties every cookie
     * that Laravel did not encrypt itself, and PHP replaces the dots in the
     * names of Matomo's cookies.
     *
     * @param Request $request
     * @return array name => value
     */
    private static function cookies(Request $request): array
    {
        $cookies = [];

        foreach (explode(';', (string)$request->headers->get('cookie', '')) as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && !isset($cookies[$parts[0]])) {
                $cookies[$parts[0]] = $parts[1];
            }
        }

        return $cookies;
    }
}
