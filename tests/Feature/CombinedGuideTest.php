<?php

namespace Tests\Feature;

use App\Models\FeedLog;
use App\Models\FeedQueue;
use App\Models\Playlist;
use App\Models\Provider;
use App\Models\User;
use App\Services\CombinedGuide\Builder;
use App\Services\M3uDownloader;
use App\Services\PlaylistStore;
use App\Services\ProviderStore;
use App\Services\ProviderValidator;
use App\Services\SchedulesDirect\Importer as SdImporter;
use App\Support\SdAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Combined guides: sources in order (Guide XML by id/name with rules, Schedules Direct by station),
 * fallback to each channel's own guide, manual choices, the Schedules Direct gate when building and
 * serving, fetching newly chosen stations once, and rebuilds when sources change. No network.
 */
class CombinedGuideTest extends TestCase
{
    use RefreshDatabase;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(storage_path('app/playlists/*.sqlite')) ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob(storage_path('app/feeds/*.sqlite')) ?: [] as $f) {
            @unlink($f);
        }
        @unlink(storage_path('app/settings/app.json'));
        $this->app->instance('sd.transport', fn ($m, $path, $body, $token) => $this->fakeSd($path, $body));
    }

    private function fakeSd(string $path, ?array $body): array
    {
        $this->calls[] = $path;
        $today = gmdate('Y-m-d');
        $start = gmdate('Y-m-d\TH:00:00\Z', time() + 3600);
        $stations = array_values(array_map(fn ($s) => (string) $s['stationID'], array_filter((array) ($body ?? []), fn ($s) => is_array($s) && isset($s['stationID']))));
        $json = match ($path) {
            '/token' => ['code' => 0, 'token' => 'tok'],
            '/status' => ['lineups' => [['lineup' => 'USA-TEST-X', 'modified' => '2026-12-01']], 'code' => 0],
            '/lineups/USA-TEST-X' => ['map' => [['stationID' => '10142', 'channel' => '202'], ['stationID' => '20000', 'channel' => '300']],
                'stations' => [['stationID' => '10142', 'name' => 'CNN', 'callsign' => 'CNN'], ['stationID' => '20000', 'name' => 'HBO', 'callsign' => 'HBO']]],
            '/schedules/md5' => array_combine($stations, array_map(fn ($s) => $s === '20000' ? [$today => ['code' => 7100, 'message' => 'no data']]
                : [$today => ['code' => 0, 'md5' => 'm']], $stations)) ?: (object) [],
            '/schedules' => array_map(fn ($s) => ['stationID' => $s, 'metadata' => ['startDate' => $today, 'md5' => 'm'],
                'programs' => [['programID' => 'EP0000000'.$s, 'airDateTime' => $start, 'duration' => 3600, 'md5' => 'p']]], $stations),
            '/programs' => array_map(fn ($pid) => ['programID' => $pid, 'md5' => 'p', 'titles' => [['title120' => 'SD '.$pid]]], (array) $body),
            default => ['code' => 9999, 'message' => 'unexpected '.$path],
        };

        return ['status' => 200, 'body' => json_encode($json)];
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    /** An Xtream provider with the playlist's channels, each with its own guide entry. */
    private function source(User $u, array $channels): Provider
    {
        $p = Provider::create(['user_id' => $u->id, 'name' => 'Grey', 'type' => 'xtream', 'url' => 'http://h', 'enabled' => true, 'refresh_hour' => 2]);
        $s = new ProviderStore($p->id);
        $s->begin();
        foreach ($channels as $i => [$name, $group, $tvg]) {
            $s->upsertChannel(['name' => $name, 'url' => "http://h/{$i}.ts", 'group' => $group, 'tvg_id' => $tvg, 'tvg_name' => '', 'tvg_logo' => ''], 'v1');
        }
        $s->commit();
        $s->begin();
        $o = $s->nextGroupOrder();
        foreach (array_unique(array_column($channels, 1)) as $g) {
            $s->upsertGroup($g, $o, 'v1');
            $o += 10;
        }
        $s->commit();
        $s->guideReloadBegin();
        foreach ($channels as [$name, , $tvg]) {
            $s->guideChannel($tvg, $name, '');
            $s->guideProgramme(['tvg_id' => $tvg, 'start' => time() + 3600, 'stop' => time() + 7200, 'title' => "own {$tvg}", 'desc' => '', 'info' => null]);
        }
        $s->guideReloadCommit();

        return $p;
    }

    /** A Guide XML provider holding [id => display name] channels, each with one programme. */
    private function xmltv(User $u, string $name, array $chans): Provider
    {
        $p = Provider::create(['user_id' => $u->id, 'name' => $name, 'type' => 'xmltv', 'url' => 'http://x/'.$name.'.xml', 'enabled' => true, 'refresh_hour' => 2]);
        $s = new ProviderStore($p->id);
        $s->guideReloadBegin();
        foreach ($chans as $id => $dn) {
            $s->guideChannel($id, $dn, 'https://logo/'.$id.'.png');
            $s->guideProgramme(['tvg_id' => $id, 'start' => time() + 3600, 'stop' => time() + 7200, 'title' => "{$name} {$id}", 'desc' => '', 'info' => null]);
        }
        $s->guideReloadCommit();

        return $p;
    }

    private function combined(User $u, Provider $src, array $sources, string $exclude = ''): array
    {
        $cg = Provider::create(['user_id' => $u->id, 'name' => 'Combined', 'type' => 'combined', 'enabled' => true, 'refresh_hour' => 2, 'refresh_minute' => 0]);
        $db = (new ProviderStore($cg->id))->pdo();
        Builder::ensureTables($db);
        Builder::setMeta($db, 'sources', json_encode($sources));
        Builder::setMeta($db, 'exclude_groups', $exclude);
        Builder::setMeta($db, 'base_provider_id', (string) $src->id);
        $pl = Playlist::create(['user_id' => $u->id, 'name' => 'PL', 'cipher' => 'cgKey123456', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $cg->id]);
        $pl->providers()->sync([$src->id]);
        (new PlaylistStore($pl->id))->seedFromProvider($src->id, new ProviderStore($src->id));

        return [$cg, $pl];
    }

    private function titles(Provider $cg): array
    {
        $out = [];
        foreach ((new ProviderStore($cg->id))->pdo()->query('SELECT tvg_id, title FROM guide') as $r) {
            $out[$r['tvg_id']] = $r['title'];
        }

        return $out;
    }

    private function epg(): string
    {
        $r = $this->get('/epg?key=cgKey123456');
        $r->assertOk();

        return $r->baseResponse instanceof StreamedResponse ? $r->streamedContent() : (string) $r->getContent();
    }

    private function sd(User $u): Provider
    {
        return Provider::create(['user_id' => $u->id, 'name' => 'SD', 'type' => 'schedulesdirect', 'username' => 'me',
            'password' => sha1('x'), 'enabled' => true, 'refresh_hour' => 2, 'refresh_minute' => 0]);
    }

    // ---------------------------------------------------------------- creating

    public function test_a_combined_guide_needs_another_provider_first(): void
    {
        $me = $this->user();
        $this->actingAs($me)->postJson('/providers', ['name' => 'Mine', 'type' => 'combined'])->assertStatus(422);
        $this->source($me, [['US: CNN', 'NEWS', 'CNN.us']]);
        $this->actingAs($me)->postJson('/providers', ['name' => 'Mine', 'type' => 'combined'])->assertCreated();
        $this->assertSame('combined', Provider::where('name', 'Mine')->value('type'));
    }

    public function test_it_is_built_for_one_provider_whose_groups_and_channels_it_covers(): void
    {
        $me = $this->user();
        $other = $this->user();
        $this->xmltv($me, 'Samsung', ['CNN.us' => 'CNN']);
        $this->actingAs($me)->postJson('/providers', ['name' => 'G', 'type' => 'combined'])
            ->assertStatus(422);   // a Guide XML provider supplies no channels to build for
        $grey = $this->source($me, [['US: CNN', 'NEWS', 'CNN.us'], ['US: HBO', 'MOVIES', 'HBO.us']]);
        $samsung = Provider::where('name', 'Samsung')->sole();
        $this->actingAs($me)->postJson('/providers', ['name' => 'G', 'type' => 'combined'])->assertCreated();
        $cg = Provider::where('type', 'combined')->sole();
        $db = (new ProviderStore($cg->id))->pdo();
        $this->assertSame((string) $grey->id, Builder::meta($db, 'base_provider_id'), 'built for the channel provider');

        // A playlist with only CNN: the guide still covers the whole provider, HBO included.
        $pl = Playlist::create(['user_id' => $me->id, 'name' => 'PL', 'cipher' => 'cgKey123456', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $cg->id]);
        $pl->providers()->sync([$grey->id]);
        Builder::setMeta($db, 'sources', json_encode([['id' => $samsung->id, 'groups' => [], 'prefix' => '', 'by_id' => true]]));
        (new Builder($cg))->run(fn () => null);
        $this->assertSame(['CNN.us' => 'Samsung CNN.us', 'HBO.us' => 'own HBO.us'], $this->titles($cg));

        $this->actingAs($me)->getJson("/providers/{$cg->id}/combined/data")->assertOk()
            ->assertJsonPath('groups', [['name' => 'NEWS', 'count' => 1], ['name' => 'MOVIES', 'count' => 1]])
            ->assertJsonPath('base_provider_id', $grey->id);

        $theirs = $this->source($other, [['US: X', 'X', 'X.us']]);
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/base", ['provider_id' => $samsung->id])->assertStatus(422);
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/base", ['provider_id' => $theirs->id])->assertStatus(422);
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/base", ['provider_id' => $grey->id])->assertOk();

        // Even planted directly, another user's provider is never read.
        Builder::setMeta($db, 'base_provider_id', (string) $theirs->id);
        $this->assertNotContains('X.us', array_column(Builder::targets($cg)['channels'], 'tvg_id'));
    }

    // ---------------------------------------------------------------- matching and building

    public function test_sources_in_order_with_rules_and_the_rest_on_their_own_guide(): void
    {
        $me = $this->user();
        $src = $this->source($me, [
            ['US: Pluto Movies', 'US-ENTERTAINMENT', 'PlutoMovies.us'],   // Samsung by tvg-id
            ['US: Bob Ross', 'US-ENTERTAINMENT', 'BobRoss.us'],           // Samsung by name
            ['FR: TF1', 'FRANCE', 'TF1.fr'],                              // French source (prefix FR)
            ['DE: TF1', 'GERMANY', 'TF1.de'],                             // same name, but not FR: no match
            ['US: Roku Kids', 'KIDS CORNER', 'RokuKids.us'],              // Roku, group rule
            ['US: Roku Kids', 'US-SPORTS', 'RokuKids2.us'],               // same name, wrong group
            ['US: Local News', 'US-LOCALS', 'LocalNews.us'],              // excluded group
        ]);
        $samsung = $this->xmltv($me, 'Samsung', ['plutomovies.us' => 'Pluto Movies', 'BobRossChan' => 'Bob Ross', 'LocalNews' => 'Local News']);
        $fr = $this->xmltv($me, 'xmltvfr', ['TF1.fr-x' => 'TF1']);
        $roku = $this->xmltv($me, 'Roku', ['rk1' => 'Roku Kids', 'PlutoMovies.us' => 'Pluto Movies']);
        [$cg] = $this->combined($me, $src, [
            ['id' => $samsung->id, 'groups' => [], 'prefix' => '', 'by_id' => true],
            ['id' => $fr->id, 'groups' => [], 'prefix' => 'FR', 'by_id' => true],
            ['id' => $roku->id, 'groups' => ['KIDS CORNER'], 'prefix' => '', 'by_id' => false],
        ], 'US-LOCALS');

        (new Builder($cg))->run(fn () => null);

        $t = $this->titles($cg);
        $this->assertSame('Samsung plutomovies.us', $t['PlutoMovies.us'], 'by tvg-id, case-insensitive; first source wins');
        $this->assertSame('Samsung BobRossChan', $t['BobRoss.us'], 'by cleaned name, listings renamed to the playlist id');
        $this->assertSame('xmltvfr TF1.fr-x', $t['TF1.fr']);
        $this->assertSame('own TF1.de', $t['TF1.de'], 'prefix rule keeps the German channel off the French source');
        $this->assertSame('Roku rk1', $t['RokuKids.us']);
        $this->assertSame('own RokuKids2.us', $t['RokuKids2.us'], 'group rule');
        $this->assertSame('own LocalNews.us', $t['LocalNews.us'], 'excluded groups keep their own guide');
    }

    public function test_manual_choices_pin_a_source_channel_or_the_own_guide_and_survive_rebuilds(): void
    {
        $me = $this->user();
        $src = $this->source($me, [['US: CNN', 'NEWS', 'CNN.us'], ['US: HBO', 'MOVIES', 'HBO.us']]);
        $samsung = $this->xmltv($me, 'Samsung', ['CNN.us' => 'CNN', 'hbo-alt' => 'Something else']);
        [$cg] = $this->combined($me, $src, [['id' => $samsung->id, 'groups' => [], 'prefix' => '', 'by_id' => true]]);
        (new Builder($cg))->run(fn () => null);

        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined", ['tvg_id' => 'CNN.us', 'mode' => 'none'])->assertOk();
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined", ['tvg_id' => 'HBO.us', 'mode' => 'pin', 'src' => $samsung->id, 'ref' => 'hbo-alt'])->assertOk();
        $this->assertSame('queued', FeedQueue::where('provider_id', $cg->id)->value('state'), 'a change queues a rebuild');
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined", ['tvg_id' => 'HBO.us', 'mode' => 'pin', 'src' => $samsung->id, 'ref' => 'nope'])->assertStatus(422);
        (new Builder($cg))->run(fn () => null);
        (new Builder($cg))->run(fn () => null);

        $t = $this->titles($cg);
        $this->assertSame('own CNN.us', $t['CNN.us']);
        $this->assertSame('Samsung hbo-alt', $t['HBO.us']);

        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined", ['tvg_id' => 'CNN.us', 'mode' => 'auto'])->assertOk();
        (new Builder($cg))->run(fn () => null);
        $this->assertSame('Samsung CNN.us', $this->titles($cg)['CNN.us']);
    }

    public function test_sources_must_be_the_users_own_guide_providers(): void
    {
        $me = $this->user();
        $other = $this->user();
        $src = $this->source($me, [['US: CNN', 'NEWS', 'CNN.us']]);
        [$cg] = $this->combined($me, $src, []);
        $theirs = $this->xmltv($other, 'Theirs', ['CNN.us' => 'CNN']);
        $mine = $this->xmltv($me, 'Mine', ['CNN.us' => 'CNN']);

        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/sources", ['sources' => [['id' => $theirs->id]]])->assertStatus(422);
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/sources", ['sources' => [['id' => $src->id]]])->assertStatus(422);
        $this->actingAs($me)->postJson("/providers/{$cg->id}/combined/sources", ['sources' => [['id' => $mine->id, 'prefix' => 'US']]])->assertOk();
        $this->assertSame([['id' => $mine->id, 'groups' => [], 'prefix' => 'US', 'by_id' => true]], Builder::sources((new ProviderStore($cg->id))->pdo()));
        $this->actingAs($other)->get("/providers/{$cg->id}/combined")->assertForbidden();
        $this->actingAs($me)->get("/providers/{$cg->id}/combined")->assertOk()->assertSee('Combined guide');
        $this->actingAs($me)->getJson("/providers/{$cg->id}/combined/data")->assertOk()->assertJsonPath('rows.0.tvg_id', 'CNN.us')
            ->assertJsonPath('groups', [['name' => 'NEWS', 'count' => 1]]);
    }

    // ---------------------------------------------------------------- Schedules Direct as a source

    public function test_schedules_direct_comes_first_only_for_the_allowed_user_and_is_never_served_after(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $src = $this->source($me, [['US: CNN', 'NEWS', 'CNN.us']]);
        $sd = $this->sd($me);
        $samsung = $this->xmltv($me, 'Samsung', ['CNN.us' => 'CNN']);
        [$cg] = $this->combined($me, $src, [
            ['id' => $sd->id, 'groups' => [], 'prefix' => '', 'by_id' => true],
            ['id' => $samsung->id, 'groups' => [], 'prefix' => '', 'by_id' => true],
        ]);
        // The SD provider's daily run fetches the station the Combined guide will choose.
        (new SdImporter($sd))->run(fn () => null);
        (new Builder($cg))->run(fn () => null);
        (new SdImporter($sd))->run(fn () => null);   // new station: fetched once
        (new Builder($cg))->run(fn () => null);
        $this->assertStringStartsWith('SD ', $this->titles($cg)['CNN.us']);
        $this->assertStringContainsString('SD EP', $this->epg());

        FeedQueue::query()->delete();
        SdAccess::select(null);
        $this->assertStringNotContainsString('SD EP', $this->epg(), 'nothing from Schedules Direct is served once the user is not allowed');
        $this->assertSame('queued', FeedQueue::where('provider_id', $cg->id)->value('state'), 'and a rebuild is queued');
        (new Builder($cg))->run(fn () => null);
        $this->assertSame('Samsung CNN.us', $this->titles($cg)['CNN.us'], 'the rebuild falls through to the next source');
        $this->assertStringContainsString('Samsung CNN.us', $this->epg());
    }

    public function test_a_newly_chosen_station_is_fetched_once_and_never_loops(): void
    {
        $this->freezeSecond();
        $me = $this->user();
        SdAccess::select($me->id);
        // HBO is a station Schedules Direct has no schedule for: it must not be re-requested forever.
        $src = $this->source($me, [['US: CNN', 'NEWS', 'CNN.us'], ['US: HBO', 'MOVIES', 'HBO.us']]);
        $sd = $this->sd($me);
        (new SdImporter($sd))->run(fn () => null);      // the day's download: nothing wanted yet
        [$cg] = $this->combined($me, $src, [['id' => $sd->id, 'groups' => [], 'prefix' => '', 'by_id' => true]]);
        FeedQueue::query()->delete();
        $this->calls = [];

        (new Builder($cg))->run(fn () => null);
        $this->assertTrue(FeedQueue::where('provider_id', $sd->id)->exists(), 'the new station is requested');
        (new SdImporter($sd))->run(fn () => null);
        $this->assertContains('/schedules', $this->calls);
        $this->assertNotContains('/status', $this->calls, 'only the new station, not a full download');
        $this->assertTrue(FeedQueue::where('provider_id', $cg->id)->exists(), 'the guide is rebuilt with it');

        FeedQueue::query()->delete();
        $this->calls = [];
        (new Builder($cg))->run(fn () => null);
        (new SdImporter($sd))->run(fn () => null);
        $this->assertFalse(FeedQueue::where('provider_id', $sd->id)->exists(), 'nothing new: no further request');
        $this->assertSame([], $this->calls);
    }

    // ---------------------------------------------------------------- rebuild triggers

    public function test_a_fallback_provider_refresh_rebuilds_the_combined_guide(): void
    {
        $me = $this->user();
        $this->app->instance(M3uDownloader::class, new class extends M3uDownloader
        {
            public function __construct() {}

            public function download(string $url, string $dest): object
            {
                $body = "#EXTM3U\n#EXTINF:-1 tvg-id=\"CNN.us\" group-title=\"NEWS\",US: CNN\nhttp://m/1.ts\n";
                file_put_contents($dest, $body);

                return (object) ['ok' => true, 'bytes' => strlen($body), 'error' => null];
            }
        });
        $m3u = Provider::create(['user_id' => $me->id, 'name' => 'List', 'type' => 'm3u', 'url' => 'http://m/get.m3u', 'enabled' => true, 'refresh_hour' => 2]);
        $cg = Provider::create(['user_id' => $me->id, 'name' => 'Combined', 'type' => 'combined', 'enabled' => true, 'refresh_hour' => 2]);
        Playlist::create(['user_id' => $me->id, 'name' => 'PL', 'cipher' => 'cgKey999999', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $cg->id])
            ->providers()->sync([$m3u->id]);
        FeedQueue::enqueue($m3u);

        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();

        $this->assertTrue(FeedLog::where('provider_id', $m3u->id)->where('message', 'like', 'Rebuilding the Combined guide%')->exists());
        $this->assertTrue(FeedLog::where('provider_id', $cg->id)->where('message', 'like', 'Done.%')->exists(), 'and it ran');
    }

    // ---------------------------------------------------------------- gzipped guide URLs

    public function test_a_gzipped_xmltv_head_is_recognised(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><tv generator-info-name="x">'.str_repeat('<channel id="a"><display-name>A</display-name></channel>', 2000).'</tv>';
        $gz = gzencode($xml);
        $this->assertTrue(ProviderValidator::contentMatchesType($gz, 'xmltv'));
        $this->assertTrue(ProviderValidator::contentMatchesType(substr($gz, 0, 4096), 'xmltv'), 'only the head is fetched');
        $this->assertFalse(ProviderValidator::contentMatchesType(gzencode('#EXTM3U nope'), 'xmltv'));
        $this->assertFalse(ProviderValidator::contentMatchesType("\x1f\x8bgarbage", 'xmltv'));
    }
}
