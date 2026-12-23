<?php

/*
|--------------------------------------------------------------------------
| Pennsylvania Legislature (palegis.us) Driver Configuration
|--------------------------------------------------------------------------
|
| This driver reads the public RSS feeds published by the Pennsylvania General
| Assembly at https://www.palegis.us/data and registers itself with the Lobbyist
| manager under the "pa" state abbreviation.
|
*/

return [
    /*
    |--------------------------------------------------------------------------
    | RSS Feed Endpoints
    |--------------------------------------------------------------------------
    |
    | The RSS feeds available per chamber. Only feed types listed here can be
    | fetched; the driver silently skips a chamber that does not publish a
    | given feed type (e.g. the Senate does not publish a "reports" feed).
    |
    */
    'endpoints' => [
        'house' => [
            'calendar' => 'https://www.palegis.us/house/rss/session/calendar',
            'calendar-tabled-bill' => 'https://www.palegis.us/house/rss/session/calendar?calendarType=calendar-tabled-bill',
            'journals' => 'https://www.palegis.us/house/rss/session/journals',
            'reports' => 'https://www.palegis.us/house/rss/session/reports',
            'votes' => 'https://www.palegis.us/house/rss/session/votes',
            'amendments' => 'https://www.palegis.us/house/rss/session/amendments',
            'members' => 'https://www.palegis.us/house/rss/session/members',
            'committee-schedule' => 'https://www.palegis.us/house/rss/committee/schedule',
            'committee-assignments' => 'https://www.palegis.us/house/rss/committee/assignments',
            'memos' => 'https://www.palegis.us/house/rss/legislation/memos',
        ],
        'senate' => [
            'calendar' => 'https://www.palegis.us/senate/rss/session/calendar',
            'journals' => 'https://www.palegis.us/senate/rss/session/journals',
            'notes' => 'https://www.palegis.us/senate/rss/session/notes',
            'votes' => 'https://www.palegis.us/senate/rss/session/votes',
            'amendments' => 'https://www.palegis.us/senate/rss/session/amendments',
            'members' => 'https://www.palegis.us/senate/rss/session/members',
            'executive-nominations' => 'https://www.palegis.us/senate/rss/session/executive-nominations',
            'committee-schedule' => 'https://www.palegis.us/senate/rss/committee/schedule',
            'committee-assignments' => 'https://www.palegis.us/senate/rss/committee/assignments',
            'memos' => 'https://www.palegis.us/senate/rss/legislation/memos',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scraped HTML Pages
    |--------------------------------------------------------------------------
    |
    | Unlike everything above, these are not RSS feeds. "session-days" lists
    | every session day of the current two-year session (palegis.us publishes
    | no feed of when a chamber itself is/was in session) -- see
    | Support\SessionDayPageParser. "members" is the member roster page,
    | which -- unlike the current-roster-only Members RSS feed -- also
    | answers to `?SessYr=YYYY` for a past General Assembly's roster -- see
    | Support\MembersPageParser. Both are scraped rather than a stable,
    | versioned contract: a redesign of either page breaks the sync silently
    | (a parse that finds nothing), unlike a malformed RSS response, which
    | fails loudly.
    |
    */
    'pages' => [
        'house' => [
            'session-days' => 'https://www.palegis.us/house/session?days',
            'members' => 'https://www.palegis.us/house/members',
            'committee-list' => 'https://www.palegis.us/house/committees/committee-list',
        ],
        'senate' => [
            'session-days' => 'https://www.palegis.us/senate/session?days',
            'members' => 'https://www.palegis.us/senate/members',
            'committee-list' => 'https://www.palegis.us/senate/committees/committee-list',
        ],
        'data' => 'https://www.palegis.us/data',
    ],

    /*
    |--------------------------------------------------------------------------
    | Request Settings
    |--------------------------------------------------------------------------
    */
    'request' => [
        'user_agent' => env('PALEGIS_USER_AGENT'),
        'contact_email' => env('PALEGIS_CONTACT_EMAIL'),
        'connect_timeout' => (int) env('PALEGIS_CONNECT_TIMEOUT', 5),
        'download_timeout' => (int) env('PALEGIS_DOWNLOAD_TIMEOUT', 90),
        'timeout' => (int) env('PALEGIS_TIMEOUT', 30),
        'retry_times' => (int) env('PALEGIS_RETRY_TIMES', 2),
        'retry_sleep_ms' => (int) env('PALEGIS_RETRY_SLEEP_MS', 200),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Caching
    |--------------------------------------------------------------------------
    */
    'cache' => [
        'enabled' => env('PALEGIS_CACHE_ENABLED', true),
        'store' => env('PALEGIS_CACHE_STORE', env('CACHE_STORE')),
        'ttl' => (int) env('PALEGIS_CACHE_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bill History Data
    |--------------------------------------------------------------------------
    |
    | The Bill History Data export (a ZIP-wrapped XML listing every bill and
    | resolution in a session, refreshed hourly on weekdays) is downloaded from
    | a fixed palegis.us endpoint. The URL is generated automatically and the
    | session defaults to the current regular session.
    |
    | Rather than caching the (large) export as a single blob, each bill is
    | cached under its own key, so no cache write ever has to serialize more
    | than one bill's data at a time. The download and parse are streamed
    | too (see BillHistoryFetcher::fetchStream()), so even a cold/expired
    | cache resyncs without holding the whole session in memory at once.
    | Run `php artisan palegis:sync-bill-history` to populate/refresh the
    | cache ahead of time; getBillHistory()/bill() lookups fall back to a
    | live download automatically if the cache is cold or has expired.
    |
    | To keep the cache warm, schedule the sync command in the app's own
    | console kernel/routes, e.g.:
    |
    |     Schedule::command('palegis:sync-bill-history')->hourly();
    |
    */
    'data' => [
        'ttl' => (int) env('PALEGIS_BILL_HISTORY_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Floor Roll Calls
    |--------------------------------------------------------------------------
    |
    | Floor roll calls (per-member vote positions) are not in any feed or in
    | the Bill History export -- they are scraped one page per roll call,
    | walked by number ("rcNum=1, 2, 3, ..."). See RollCallEnumerator.
    |
    | A completed roll call is cached forever regardless of `cache.enabled`
    | above: it is immutable history, not a live response that can go stale,
    | and not caching it would make walking a real session's worth of roll
    | calls (well over a thousand pages) impractical to ever repeat.
    |
    */
    'roll_calls' => [
        // Consecutive missing roll call numbers before concluding a
        // chamber's list ends there. Generous rather than tight, so one
        // transient failure cannot silently truncate the walk.
        'max_consecutive_misses' => (int) env('PALEGIS_ROLL_CALL_MAX_MISSES', 5),

        // An absolute stop, independent of the above -- not a realistic
        // session length, but a guarantee the walk always terminates even if
        // the server were to answer every request with an unrelated success.
        'hard_ceiling' => (int) env('PALEGIS_ROLL_CALL_HARD_CEILING', 5000),

        // Known-good identifiers `php artisan palegis:verify-scrapers` checks
        // against, so a page redesign is caught as a CI failure rather than a
        // silent empty parse the next time the sync actually runs. These are
        // real, permanent history for the 2025-2026 session and never
        // change -- update them once that session ends and its pages age out.
        'verify' => [
            'session' => env('PALEGIS_VERIFY_SESSION', '2025_0'),
            'floor_rc_num' => (int) env('PALEGIS_VERIFY_FLOOR_RC_NUM', 1),
            'committee_code' => env('PALEGIS_VERIFY_COMMITTEE_CODE', '64'),
            'committee_rc_num' => (int) env('PALEGIS_VERIFY_COMMITTEE_RC_NUM', 1920),
        ],
    ],
];
