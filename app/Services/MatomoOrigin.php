<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Class MatomoOrigin
 *
 * Carries a buyer's Matomo visitor and source from the browser that made an
 * order to the browser that opens its thanks page.
 *
 * A buyer who starts in an in-app browser (Instagram, Facebook, TikTok) pays
 * in a bank app, which opens the return URL in Safari or Chrome. That browser
 * has none of the Matomo cookies, so without this Matomo counts a new visitor
 * and the order loses the campaign that brought the buyer in.
 *
 * Matomo itself is loaded by Google Tag Manager (layouts/blocks/gtag), which
 * is why this reads the cookies of the tracker and talks to it through the
 * `_paq` queue: neither needs a change in the container.
 *
 * @package App\Services
 */
class MatomoOrigin
{
    /** Matomo's cookies: `_pk_id.<site>.<hash>` (the visitor) and `_pk_ref.<site>.<hash>` (the source). */
    const VISITOR_COOKIE = '_pk_id.';
    const SOURCE_COOKIE = '_pk_ref.';

    const MAX_NAME_LENGTH = 255;
    const MAX_URL_LENGTH = 1024;

    /**
     * What Matomo knows about the browser that sends this request.
     *
     * @param Request $request
     * @return array|null `visitor`, and `campaign`, `keyword` and `referrer` when there are any;
     *  null for a browser without a Matomo visitor
     */
    public static function fromRequest(Request $request): ?array
    {
        $cookies = self::cookies($request);

        foreach ($cookies as $name => $value) {
            if (strpos($name, self::VISITOR_COOKIE) !== 0) {
                continue;
            }

            $visitor = self::visitorId(explode('.', $value)[0]);
            if (!$visitor) {
                continue;
            }

            // The source cookie of the same site and cookie domain.
            $source = $cookies[self::SOURCE_COOKIE . substr($name, strlen(self::VISITOR_COOKIE))] ?? null;

            return array_merge([ 'visitor' => $visitor ], self::source($source));
        }

        return null;
    }

    /**
     * The commands for the Matomo tracker (`_paq.push(...)`) that make the
     * browser of this request go on as the visitor of $origin. Empty when it
     * already is that visitor, so the buyer who stays in one browser keeps
     * the cookies as they are.
     *
     * @param array|null $origin as returned by fromRequest()
     * @param Request $request
     * @return array
     */
    public static function trackerCommands(?array $origin, Request $request): array
    {
        $visitor = self::visitorId($origin['visitor'] ?? null);
        if (!$visitor) {
            return [];
        }

        $current = self::fromRequest($request);
        if ($current && $current['visitor'] === $visitor) {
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
    private static function source(?string $cookie): array
    {
        $values = $cookie === null ? null : json_decode($cookie, true);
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
     * The cookies as the browser sent them. Not $request->cookie(): the
     * EncryptCookies middleware empties every cookie that Laravel did not
     * encrypt itself, and PHP replaces the dots in these names.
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
                $cookies[$parts[0]] = rawurldecode($parts[1]);
            }
        }

        return $cookies;
    }
}
