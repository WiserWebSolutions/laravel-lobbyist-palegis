<?php

namespace WiserWebSolutions\LaravelPalegis\Tests;

use Illuminate\Support\Facades\Http;
use WiserWebSolutions\LaravelPalegis\Exceptions\PalegisException;
use WiserWebSolutions\LaravelPalegis\LaravelPalegis;
use WiserWebSolutions\LaravelPalegis\PalegisDriver;
use WiserWebSolutions\Lobbyist\Data\BillText;
use WiserWebSolutions\Lobbyist\Data\Legislator;
use WiserWebSolutions\Lobbyist\Data\Vote;
use WiserWebSolutions\Lobbyist\Enums\Chamber;
use WiserWebSolutions\Lobbyist\Enums\StateEnum;
use WiserWebSolutions\Lobbyist\Exceptions\LobbyistException;
use WiserWebSolutions\Lobbyist\Exceptions\UnsupportedOperationException;

class PalegisDriverTest extends TestCase
{
    private function driver(): PalegisDriver
    {
        return new PalegisDriver(new LaravelPalegis);
    }

    public function test_list_votes_merges_both_chambers(): void
    {
        Http::fake([
            'www.palegis.us/house/rss/session/votes' => Http::response(
                $this->rssXml([['title' => 'House Vote on HB100', 'guid' => 'hv1']])
            ),
            'www.palegis.us/senate/rss/session/votes' => Http::response(
                $this->rssXml([['title' => 'Senate Vote on SB200', 'guid' => 'sv1']])
            ),
        ]);

        $votes = $this->driver()->setStateContext('PA')->votes();

        $this->assertCount(2, $votes);
        Http::assertSent(fn ($request) => str_starts_with($request->header('User-Agent')[0] ?? '', 'Laravel-Lobbyist-Palegis/')
            && str_ends_with($request->header('User-Agent')[0], ' (+https://github.com/WiserWebSolutions/laravel-lobbyist-palegis)')
            && ! $request->hasHeader('From')
        );
        $this->assertContainsOnlyInstancesOf(Vote::class, $votes);
        $this->assertSame(Chamber::House, $votes->byChamber(Chamber::House)->first()->chamber);
        $this->assertSame(Chamber::Senate, $votes->byChamber(Chamber::Senate)->first()->chamber);
    }

    private function fakeMembersFeeds(): void
    {
        Http::fake([
            'www.palegis.us/house/rss/session/members' => Http::response(
                $this->rssXml([
                    ['title' => 'Rep. Jane Doe', 'link' => 'https://www.palegis.us/member/1', 'guid' => 'm1'],
                ])
            ),
            'www.palegis.us/senate/rss/session/members' => Http::response(
                $this->rssXml([
                    ['title' => 'Sen. John Roe', 'link' => 'https://www.palegis.us/member/2', 'guid' => 'm2'],
                ])
            ),
        ]);
    }

    public function test_legislators_merges_both_chambers(): void
    {
        config([
            'palegis.request.user_agent' => 'Example/1.0',
            'palegis.request.contact_email' => 'data@example.com',
        ]);
        $this->fakeMembersFeeds();

        $legislators = $this->driver()->setStateContext('PA')->legislators();

        $this->assertCount(2, $legislators);
        Http::assertSent(fn ($request) => $request->header('User-Agent') === ['Example/1.0']
            && $request->header('From') === ['data@example.com']
        );
        $this->assertContainsOnlyInstancesOf(Legislator::class, $legislators);
        $this->assertSame('Rep. Jane Doe', $legislators->byChamber(Chamber::House)->first()->name);
        $this->assertSame('Sen. John Roe', $legislators->byChamber(Chamber::Senate)->first()->name);
    }

    public function test_representatives_and_senators_are_filtered_by_chamber(): void
    {
        $this->fakeMembersFeeds();

        $driver = $this->driver()->setStateContext('PA');

        $reps = $driver->representatives();
        $this->assertCount(1, $reps);
        $this->assertSame('Rep. Jane Doe', $reps->first()->name);

        $senators = $driver->senators();
        $this->assertCount(1, $senators);
        $this->assertSame('Sen. John Roe', $senators->first()->name);
    }

    /**
     * A trimmed excerpt of a real `/{chamber}/members?SessYr=YYYY` page: one
     * member card, mirroring the real markup's whitespace and attribute order.
     */
    private function membersPage(string $chamber, string $bioSlugPrefix, string $name, string $lastSlug, string $id): string
    {
        return <<<HTML
        <div class="col-6 col-sm-6 col-lg-3 member mb-4" data-name="{$lastSlug} {$name}" data-county="TEST COUNTY" data-party="D" data-district="001" data-leadership="">
            <span class="thumb-info shadow-lg bg-white rounded-bottom h-100" style="max-width:200px;">
                <a href=" /{$chamber}/members/bio/{$id}/{$bioSlugPrefix}-{$lastSlug}" class="thumb-info-wrapper">
                        <img src="https://www.palegis.us/resources/images/members/200/{$id}.jpg?20260915" class="card-img-top" alt="Photo">
                        <span class="thumb-info-title">
                            <span class="thumb-info-inner">{$name}</span>
                            <span class="thumb-info-type bg-party-D"> Democrat<br>District 1</span>
                        </span>
                </a>
                <div class="thumb-info-caption px-1"></div>
            </span>
        </div>
        HTML;
    }

    public function test_legislators_for_session_merges_both_chambers(): void
    {
        Http::fake([
            'www.palegis.us/house/members?SessYr=2007' => Http::response(
                $this->membersPage('house', 'rep', 'Jane Doe', 'doe', '209')
            ),
            'www.palegis.us/senate/members?SessYr=2007' => Http::response(
                $this->membersPage('senate', 'sen', 'John Roe', 'roe', '1187')
            ),
        ]);

        $legislators = $this->driver()->setStateContext('PA')->legislatorsForSession('2007_0');

        $this->assertCount(2, $legislators);
        $this->assertContainsOnlyInstancesOf(Legislator::class, $legislators);
        $this->assertSame('Jane Doe', $legislators->byChamber(Chamber::House)->first()->name);
        $this->assertSame('John Roe', $legislators->byChamber(Chamber::Senate)->first()->name);
        $this->assertSame('209', $legislators->byChamber(Chamber::House)->first()->id);
        $this->assertSame(
            'https://www.palegis.us/resources/images/members/200/209.jpg?20260915',
            $legislators->byChamber(Chamber::House)->first()->imageUrl,
        );
    }

    public function test_representatives_and_senators_for_session_are_filtered_by_chamber(): void
    {
        Http::fake([
            'www.palegis.us/house/members?SessYr=2009' => Http::response(
                $this->membersPage('house', 'rep', 'Jane Doe', 'doe', '209')
            ),
            'www.palegis.us/senate/members?SessYr=2009' => Http::response(
                $this->membersPage('senate', 'sen', 'John Roe', 'roe', '1187')
            ),
        ]);

        $driver = $this->driver()->setStateContext('PA');

        $reps = $driver->representativesForSession('2009_0');
        $this->assertCount(1, $reps);
        $this->assertSame('Jane Doe', $reps->first()->name);

        $senators = $driver->senatorsForSession('2009_0');
        $this->assertCount(1, $senators);
        $this->assertSame('John Roe', $senators->first()->name);
    }

    public function test_legislators_for_session_without_a_session_gets_the_current_roster(): void
    {
        Http::fake([
            'www.palegis.us/house/members' => Http::response(
                $this->membersPage('house', 'rep', 'Jane Doe', 'doe', '209')
            ),
            'www.palegis.us/senate/members' => Http::response(
                $this->membersPage('senate', 'sen', 'John Roe', 'roe', '1187')
            ),
        ]);

        $legislators = $this->driver()->setStateContext('PA')->legislatorsForSession();

        $this->assertCount(2, $legislators);
    }

    public function test_list_sessions_returns_synthetic_pa_session(): void
    {
        $sessions = $this->driver()->setStateContext('PA')->sessions();

        $this->assertCount(1, $sessions);
        $this->assertSame(StateEnum::PA, $sessions->first()->state);
    }

    public function test_bill_text_history_maps_printers_numbers_from_the_bill_history_record(): void
    {
        $this->fakeBillHistory();

        $history = $this->driver()->setStateContext('PA')->billTextHistory('HB17');

        $this->assertCount(1, $history);
        $this->assertContainsOnlyInstancesOf(BillText::class, $history);
        $this->assertSame('https://www.palegis.us/legislation/bills/text/HTM/2025/0/HB0017/PN0002', $history->first()->url);
        $this->assertSame('01/08/25', $history->first()->date?->format('m/d/y'));
        $this->assertNull($history->first()->content);
    }

    public function test_bill_text_returns_the_latest_version_with_fetched_content(): void
    {
        $this->fakeBillHistory();

        Http::fake([
            'www.palegis.us/legislation/bills/text/HTM/2025/0/HB0017/PN0002' => Http::response(
                '<html><body><p>bill text</p></body></html>'
            ),
        ]);

        $text = $this->driver()->setStateContext('PA')->billText('HB17');

        $this->assertInstanceOf(BillText::class, $text);
        $this->assertSame('https://www.palegis.us/legislation/bills/text/HTM/2025/0/HB0017/PN0002', $text->url);
        $this->assertSame('bill text', $text->content);
        $this->assertSame('bill text', $text->toString());
    }

    public function test_bill_text_throws_when_the_bill_has_no_printers_numbers(): void
    {
        $this->fakeBillHistory();

        $this->expectException(PalegisException::class);
        $this->expectExceptionMessageMatches('/no text versions/');

        $this->driver()->setStateContext('PA')->billText('SB100');
    }

    public function test_bill_returns_a_fluent_text_accessor(): void
    {
        $this->fakeBillHistory();

        // bill()->text() is populated straight from the already-fetched Bill
        // History record, so the HTML/PDF links work with no extra request —
        // but the literal text (toString()) requires an explicit driver
        // fetch via billText(), since Bill::text() never performs I/O itself.
        $text = $this->driver()->setStateContext('PA')->bill('HB17')->text();

        $this->assertSame('https://www.palegis.us/legislation/bills/text/HTM/2025/0/HB0017/PN0002', $text->toHTML());
        $this->assertSame('https://www.palegis.us/legislation/bills/text/PDF/2025/0/HB0017/PN0002', $text->toPDF());

        $this->expectException(LobbyistException::class);
        $this->expectExceptionMessageMatches('/does not have bill text support \(toString\(\)\)/');

        $text->toString();
    }

    public function test_bill_text_accessor_throws_when_the_bill_has_no_printers_numbers(): void
    {
        $this->fakeBillHistory();

        $this->expectException(LobbyistException::class);
        $this->expectExceptionMessageMatches('/does not have bill text support/');

        $this->driver()->setStateContext('PA')->bill('SB100')->text()->toHTML();
    }

    public function test_unsupported_lookups_throw(): void
    {
        $driver = $this->driver();

        $this->expectException(UnsupportedOperationException::class);
        $driver->vote(1);
    }

    public function test_invalid_xml_throws_palegis_exception(): void
    {
        Http::fake([
            'www.palegis.us/*' => Http::response('this is not xml'),
        ]);

        $this->expectException(PalegisException::class);
        $this->expectExceptionMessageMatches('/Invalid RSS response/');

        $this->driver()->setStateContext('PA')->votes();
    }

    public function test_failed_feed_request_throws_with_attempted_url(): void
    {
        Http::fake([
            'www.palegis.us/*' => Http::response('boom', 500),
        ]);

        try {
            $this->driver()->setStateContext('PA')->votes();
            $this->fail('Expected a PalegisException.');
        } catch (PalegisException $e) {
            $this->assertStringContainsString('www.palegis.us', $e->getMessage());
            $this->assertStringContainsString('HTTP status 500', $e->getMessage());
        }
    }
}
