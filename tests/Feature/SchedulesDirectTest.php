<?php

namespace Tests\Feature;

use App\Models\FeedLog;
use App\Models\FeedQueue;
use App\Models\Playlist;
use App\Models\Provider;
use App\Models\User;
use App\Services\M3uDownloader;
use App\Services\PlaylistStore;
use App\Services\ProviderStore;
use App\Services\SchedulesDirect\Client;
use App\Services\SchedulesDirect\Importer;
use App\Services\SchedulesDirect\Matcher;
use App\Services\SchedulesDirect\SdAuthException;
use App\Support\SdAccess;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Schedules Direct: the one-user gate on every path, the matcher's tuned rules, the importer's
 * delta fetching and fallback, and the never-retry rule for refused logins. No test reaches the
 * network: 'sd.transport' replays canned API responses and records every call.
 */
class SchedulesDirectTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> paths requested, in order */
    private array $calls = [];

    private bool $refuseLogin = false;

    private string $md5 = 'md5-a';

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
        $this->app->instance('sd.transport', fn ($m, $path, $body, $token) => $this->fake($m, $path, $body));
    }

    private function fake(string $method, string $path, ?array $body): array
    {
        $this->calls[] = $path;
        $today = gmdate('Y-m-d');
        $start = gmdate('Y-m-d\TH:00:00\Z', time() + 3600);
        $json = match ($path) {
            '/token' => $this->refuseLogin ? ['code' => 4003, 'message' => 'Invalid username or password.'] : ['code' => 0, 'token' => 'tok'],
            '/status' => ['account' => ['expires' => '2028-01-02T00:00:00Z'], 'lineups' => [['lineup' => 'USA-TEST-X', 'modified' => '2026-12-01']], 'code' => 0],
            '/lineups/USA-TEST-X' => ['map' => [['stationID' => '10142', 'channel' => '202']],
                'stations' => [['stationID' => '10142', 'name' => 'CNN', 'callsign' => 'CNN', 'stationLogo' => [['URL' => 'https://logo/cnn.png']]]]],
            '/schedules/md5' => ['10142' => [$today => ['code' => 0, 'md5' => $this->md5]]],
            '/schedules' => [['stationID' => '10142', 'metadata' => ['startDate' => $today, 'md5' => $this->md5], 'programs' => [
                ['programID' => 'EP012345670344', 'airDateTime' => $start, 'duration' => 3600, 'md5' => 'p1', 'new' => true, 'liveTapeDelay' => 'Live'],
            ]]],
            '/programs' => [['programID' => 'EP012345670344', 'md5' => 'p1', 'titles' => [['title120' => 'CNN Newsroom']],
                'episodeTitle150' => 'Storm Watch', 'descriptions' => ['description1000' => [['description' => 'The latest news.']]],
                'genres' => ['News', 'Talk'], 'originalAirDate' => '2026-12-26',
                'metadata' => [['Gracenote' => ['season' => 2026, 'episode' => 344]]]]],
            default => ['code' => 9999, 'message' => 'unexpected '.$path],
        };

        return ['status' => 200, 'body' => json_encode($json)];
    }

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function sdProvider(User $u): Provider
    {
        return Provider::create(['user_id' => $u->id, 'name' => 'SD', 'type' => 'schedulesdirect', 'username' => 'me',
            'password' => sha1('secret'), 'enabled' => true, 'refresh_hour' => 2, 'refresh_minute' => 0]);
    }

    /** A source provider with two channels (one has its own guide), and a playlist using $guide. */
    private function playlist(User $u, Provider $guide): Playlist
    {
        $src = Provider::create(['user_id' => $u->id, 'name' => 'Src', 'type' => 'xtream', 'url' => 'http://h', 'enabled' => true, 'refresh_hour' => 2]);
        $s = new ProviderStore($src->id);
        $s->begin();
        $s->upsertChannel(['name' => 'US: CNN', 'url' => 'http://h/1.ts', 'group' => 'US-NEWS', 'tvg_id' => 'CNN.us', 'tvg_name' => '', 'tvg_logo' => ''], 'v1');
        $s->upsertChannel(['name' => 'US: Mystery Local', 'url' => 'http://h/2.ts', 'group' => 'US-LOCALS', 'tvg_id' => 'Local.us', 'tvg_name' => '', 'tvg_logo' => ''], 'v1');
        $s->commit();
        $s->begin();
        $o = $s->nextGroupOrder();
        foreach (['US-NEWS', 'US-LOCALS'] as $g) {
            $s->upsertGroup($g, $o, 'v1');
            $o += 10;
        }
        $s->commit();
        $s->guideReloadBegin();
        $s->guideChannel('Local.us', 'Local', '');
        $s->guideChannel('CNN.us', 'CNN', '');
        foreach (['Local.us' => 'Local News', 'CNN.us' => 'Provider CNN'] as $t => $title) {
            $s->guideProgramme(['tvg_id' => $t, 'start' => time() + 3600, 'stop' => time() + 7200, 'title' => $title, 'desc' => '', 'info' => null]);
        }
        $s->guideReloadCommit();

        $pl = Playlist::create(['user_id' => $u->id, 'name' => 'PL', 'cipher' => 'sdKey123456', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $guide->id]);
        $pl->providers()->sync([$src->id]);
        (new PlaylistStore($pl->id))->seedFromProvider($src->id, new ProviderStore($src->id));

        return $pl;
    }

    private function epg(): string
    {
        $r = $this->get('/epg?key=sdKey123456');
        $r->assertOk();

        return $r->baseResponse instanceof StreamedResponse ? $r->streamedContent() : (string) $r->getContent();
    }

    private function guide(Provider $p): array
    {
        $db = (new ProviderStore($p->id))->pdo();

        return $db->query('SELECT tvg_id, title, sub_title, info FROM guide ORDER BY tvg_id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ---------------------------------------------------------------- the one-user gate

    public function test_only_the_chosen_user_can_add_a_schedules_direct_provider(): void
    {
        $me = $this->user();
        $other = $this->user();
        SdAccess::select($me->id);
        $form = ['name' => 'SD', 'type' => 'schedulesdirect', 'username' => 'me', 'password' => 'secret'];

        $this->actingAs($other)->postJson('/providers', $form)->assertForbidden();
        $this->actingAs($me)->postJson('/providers', $form)->assertCreated();
        $this->assertSame(sha1('secret'), Provider::where('type', 'schedulesdirect')->sole()->password, 'only the hash is kept');
        $this->actingAs($me)->postJson('/providers', $form)->assertStatus(422);   // one account each
    }

    public function test_nobody_can_use_it_until_an_admin_chooses_a_user(): void
    {
        $me = $this->user();
        $this->actingAs($me)->postJson('/providers', ['name' => 'SD', 'type' => 'schedulesdirect', 'username' => 'me', 'password' => 'x'])
            ->assertForbidden();
        $this->assertSame([], $this->calls, 'no login is even attempted');
    }

    public function test_choosing_another_user_disables_and_wipes_the_previous_users_provider(): void
    {
        $me = $this->user();
        $other = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);

        $this->assertSame(1, SdAccess::select($other->id));

        $p->refresh();
        $this->assertFalse($p->enabled);
        $this->assertNull($p->password);
        $this->actingAs($me)->postJson("/providers/{$p->id}/refresh")->assertForbidden();
        $this->actingAs($me)->postJson("/providers/{$p->id}/toggle")->assertForbidden();
    }

    public function test_the_edit_form_never_receives_the_password_hash(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);

        $this->actingAs($me)->getJson("/providers/{$p->id}")->assertOk()->assertJsonPath('password', '');
    }

    public function test_epg_stops_serving_schedules_direct_data_when_the_user_is_no_longer_chosen(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);

        $this->assertStringContainsString('CNN Newsroom', $this->epg());
        SdAccess::select(null);
        $this->assertStringNotContainsString('CNN Newsroom', $this->epg());
        $this->assertStringContainsString('<tv>', $this->epg(), 'an empty guide, not an error');
    }

    public function test_the_pages_render_for_the_chosen_user_only(): void
    {
        $me = $this->user();
        $other = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);

        $this->actingAs($me)->get("/providers/{$p->id}/matches")->assertOk()->assertSee('Schedules Direct matches');
        $this->actingAs($me)->getJson("/providers/{$p->id}/matches/data")->assertOk()
            ->assertJsonPath('rows.0.tvg_id', 'CNN.us')->assertJsonPath('rows.0.station_id', '10142');
        $this->actingAs($me)->get('/providers')->assertOk()->assertSee('value="schedulesdirect"', false);
        $this->actingAs($other)->get("/providers/{$p->id}/matches")->assertForbidden();
        $this->actingAs($other)->get('/providers')->assertOk()->assertDontSee('value="schedulesdirect"', false);
    }

    public function test_the_admin_chooses_the_user_on_the_configuration_page(): void
    {
        $admin = $this->user();
        $admin->forceFill(['is_admin' => true, 'status' => 'active', 'must_change_password' => false])->save();
        $me = $this->user();
        $prefix = config('guidearr.admin.path', 'admin');
        $base = ['serve_max_ips' => 5, 'serve_window_hours' => 24, 'worker_limit' => 2];   // always on the form

        $this->actingAs($admin)->get("/{$prefix}/config")->assertOk()->assertSee('name="schedules_direct_user_id"', false);
        $this->actingAs($admin)->put(route('admin.settings.update'), $base + ['sd_section' => 1, 'schedules_direct_user_id' => $me->id])->assertSessionHasNoErrors();
        $this->assertSame($me->id, SdAccess::userId());
        $this->actingAs($admin)->put(route('admin.settings.update'), $base)->assertSessionHasNoErrors();
        $this->assertSame($me->id, SdAccess::userId(), 'a post without the section leaves it alone');
        $this->actingAs($admin)->put(route('admin.settings.update'), $base + ['sd_section' => 1, 'schedules_direct_user_id' => 0])->assertSessionHasNoErrors();
        $this->assertNull(SdAccess::userId());
    }

    // ---------------------------------------------------------------- importer

    public function test_matched_channels_get_schedules_direct_and_the_rest_keep_their_own_guide(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);

        $r = (new Importer($p))->run(fn () => null);

        $this->assertSame(1, $r['sd_channels']);
        $this->assertSame(1, $r['fallback_channels']);
        $rows = array_column($this->guide($p), null, 'tvg_id');
        $this->assertSame('CNN Newsroom', $rows['CNN.us']['title']);
        $this->assertSame('Storm Watch', $rows['CNN.us']['sub_title']);
        $info = json_decode($rows['CNN.us']['info'], true);
        $this->assertSame(['News', 'Talk'], $info['c']);
        $this->assertSame(['xmltv_ns' => '2025.343.', 'onscreen' => 'S2026E344', 'dd_progid' => 'EP01234567.0344'], $info['e']);
        $this->assertSame(['new' => '1', 'live' => '1'], $info['f']);
        $this->assertSame('Local News', $rows['Local.us']['title'], 'unmatched channel keeps its provider guide');
    }

    public function test_unchanged_schedules_and_programmes_are_not_downloaded_again(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);
        $this->calls = [];

        (new Importer($p))->run(fn () => null);

        $this->assertNotContains('/schedules', $this->calls);
        $this->assertNotContains('/programs', $this->calls);
        $this->assertNotContains('/lineups/USA-TEST-X', $this->calls, 'lineup unchanged since last time');

        $this->md5 = 'md5-b';
        $this->calls = [];
        $this->travelTo($this->afterNextSlot());
        (new Importer($p))->run(fn () => null);
        $this->assertContains('/schedules', $this->calls, 'a changed md5 is fetched');
    }

    /** One minute past the provider's next 02:00 refresh time. */
    private function afterNextSlot(int $minutes = 1): CarbonInterface
    {
        $slot = now()->setTime(2, 0, 0);
        if ($slot->lessThanOrEqualTo(now())) {
            $slot = $slot->addDay();
        }

        return $slot->addMinutes($minutes);
    }

    public function test_schedules_direct_is_contacted_at_most_once_per_guide_day(): void
    {
        $this->freezeSecond();
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);
        $this->assertContains('/token', $this->calls);

        // Refresh after refresh the same day: not one request, but the guide is still rebuilt.
        $this->calls = [];
        for ($i = 0; $i < 5; $i++) {
            $r = (new Importer($p))->run(fn () => null);
            $this->actingAs($me)->postJson("/providers/{$p->id}/matches/recheck")->assertOk();
            $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();
        }
        $this->assertSame([], $this->calls, 'no Schedules Direct request until the next guide day');
        $this->assertFalse($r['downloaded']);
        $this->assertSame('CNN Newsroom', array_column($this->guide($p), null, 'tvg_id')['CNN.us']['title']);

        $this->travelTo($this->afterNextSlot(-2));   // just before the next refresh time
        $this->freezeSecond();
        (new Importer($p))->run(fn () => null);
        $this->assertSame([], $this->calls);

        $this->travelTo($this->afterNextSlot());      // just after it
        $this->freezeSecond();
        $this->assertTrue((new Importer($p))->run(fn () => null)['downloaded']);
        $this->assertContains('/schedules/md5', $this->calls);
    }

    public function test_a_re_check_applies_a_manual_choice_without_contacting_schedules_direct(): void
    {
        $this->freezeSecond();
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);
        $this->calls = [];

        $this->actingAs($me)->postJson("/providers/{$p->id}/matches", ['tvg_id' => 'CNN.us', 'mode' => 'none'])->assertOk();
        (new Importer($p))->run(fn () => null);

        $this->assertSame([], $this->calls);
        $this->assertSame('Provider CNN', array_column($this->guide($p), null, 'tvg_id')['CNN.us']['title']);
    }

    public function test_a_different_account_downloads_at_once(): void
    {
        $this->freezeSecond();
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);
        $p->forceFill(['username' => 'someone-else'])->save();
        $this->calls = [];

        $this->assertTrue((new Importer($p->fresh()))->run(fn () => null)['downloaded']);
        $this->assertContains('/token', $this->calls);
    }

    public function test_login_tests_from_the_form_are_rate_limited(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $this->refuseLogin = true;
        $form = ['name' => 'SD', 'type' => 'schedulesdirect', 'username' => 'me', 'password' => 'wrong'];
        for ($i = 0; $i < 8; $i++) {
            $this->actingAs($me)->postJson('/providers', $form)->assertStatus(422);
        }
        $this->assertCount(5, $this->calls, 'five login tests an hour, then refused without contacting Schedules Direct');
    }

    private function m3uSource(User $u): Provider
    {
        $this->app->instance(M3uDownloader::class, new class extends M3uDownloader
        {
            public function __construct() {}

            public function download(string $url, string $dest): object
            {
                $body = "#EXTM3U\n#EXTINF:-1 tvg-id=\"CNN.us\" group-title=\"US-NEWS\",US: CNN\nhttp://m/1.ts\n";
                file_put_contents($dest, $body);

                return (object) ['ok' => true, 'bytes' => strlen($body), 'error' => null];
            }
        });

        return Provider::create(['user_id' => $u->id, 'name' => 'List', 'type' => 'm3u', 'url' => 'http://m/get.m3u', 'enabled' => true, 'refresh_hour' => 2]);
    }

    public function test_a_source_provider_refresh_rebuilds_the_schedules_direct_guide_that_falls_back_on_it(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $sd = $this->sdProvider($me);
        $src = $this->m3uSource($me);
        $pl = Playlist::create(['user_id' => $me->id, 'name' => 'PL', 'cipher' => 'sdKey654321', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $sd->id]);
        $pl->providers()->sync([$src->id]);
        FeedQueue::enqueue($src);

        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();

        $this->assertTrue(FeedLog::where('provider_id', $src->id)->where('message', 'like', 'Rebuilding the Schedules Direct guide%')->exists());
        $this->assertTrue(FeedQueue::where('provider_id', $sd->id)->exists(), 'the Schedules Direct guide was queued for a rebuild');
    }

    public function test_an_unrelated_or_disallowed_source_queues_no_rebuild(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $sd = $this->sdProvider($me);
        $src = $this->m3uSource($me);
        $pl = Playlist::create(['user_id' => $me->id, 'name' => 'PL', 'cipher' => 'sdKey654321', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => null]);
        $pl->providers()->sync([$src->id]);
        // Another playlist does use the guide, but not this source.
        Playlist::create(['user_id' => $me->id, 'name' => 'PL2', 'cipher' => 'sdKey111111', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $sd->id]);
        FeedQueue::enqueue($src);
        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();
        $this->assertFalse(FeedLog::where('provider_id', $sd->id)->exists(), 'no playlist uses both');

        $pl->forceFill(['guide_provider_id' => $sd->id])->save();
        SdAccess::select(null);
        $sd->fresh()->forceFill(['enabled' => true])->save();   // even if somehow re-enabled
        FeedQueue::enqueue($src);
        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();
        $this->assertFalse(FeedLog::where('provider_id', $sd->id)->exists(), 'not while Schedules Direct is off for this user');
        $this->assertSame([], $this->calls);
    }

    public function test_a_manual_choice_survives_a_re_check_and_excluded_groups_are_never_matched(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->playlist($me, $p);
        (new Importer($p))->run(fn () => null);

        FeedQueue::query()->delete();
        $this->actingAs($me)->postJson("/providers/{$p->id}/matches", ['tvg_id' => 'CNN.us', 'mode' => 'none'])->assertOk();
        $this->assertSame('queued', FeedQueue::where('provider_id', $p->id)->value('state'), 'a change queues a re-check at once');
        (new Importer($p))->run(fn () => null);
        (new Importer($p))->run(fn () => null);   // and still there after a second re-check

        $rows = array_column($this->guide($p), null, 'tvg_id');
        $this->assertSame('Provider CNN', $rows['CNN.us']['title'], '"own guide" kept through the re-check');

        FeedQueue::query()->delete();
        $this->actingAs($me)->postJson("/providers/{$p->id}/matches", ['tvg_id' => 'CNN.us', 'mode' => 'auto'])->assertOk();
        $this->assertSame('queued', FeedQueue::where('provider_id', $p->id)->value('state'), 'so does going back to automatic');
        $this->assertSame(0, (int) (new ProviderStore($p->id))->pdo()->query("SELECT COUNT(*) FROM sd_map WHERE tvg_id = 'CNN.us' AND manual = 1")->fetchColumn());
        $this->actingAs($me)->postJson("/providers/{$p->id}/matches/settings", ['exclude_groups' => "US-NEWS\n"])->assertOk();
        (new Importer($p))->run(fn () => null);
        $rows = array_column($this->guide($p), null, 'tvg_id');
        $this->assertSame('Provider CNN', $rows['CNN.us']['title'], 'an excluded group keeps its own guide');
    }

    public function test_a_refused_login_disables_the_provider_and_is_never_retried(): void
    {
        $me = $this->user();
        SdAccess::select($me->id);
        $p = $this->sdProvider($me);
        $this->refuseLogin = true;
        FeedQueue::enqueue($p);

        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();

        $this->assertSame(['/token'], $this->calls, 'one login attempt, nothing more');
        $this->assertFalse($p->fresh()->enabled);
        $this->assertNull(FeedQueue::first(), 'the job is gone, so nothing retries the login');
    }

    public function test_the_client_reports_a_refused_login_as_an_auth_failure(): void
    {
        $this->refuseLogin = true;
        $this->expectException(SdAuthException::class);
        (new Client('me', sha1('x')))->login();
    }

    // ---------------------------------------------------------------- matcher

    private function matcher(): Matcher
    {
        return new Matcher([
            ['station_id' => '1', 'name' => 'KMGH', 'callsign' => 'KMGH', 'channel' => '7', 'country' => 'us'],
            ['station_id' => '2', 'name' => 'AMC', 'callsign' => 'AMC', 'channel' => '254', 'country' => 'us'],
            ['station_id' => '3', 'name' => 'AMC West', 'callsign' => 'AMCW', 'channel' => '255', 'country' => 'us'],
            ['station_id' => '4', 'name' => 'Sportsnet Ontario HD', 'callsign' => 'SNOHD', 'channel' => '405', 'country' => 'ca'],
            ['station_id' => '5', 'name' => 'Fox Sports 1', 'callsign' => 'FS1', 'channel' => '219', 'country' => 'us'],
            ['station_id' => '6', 'name' => 'Discovery Channel', 'callsign' => 'DSC', 'channel' => '278', 'country' => 'us'],
            ['station_id' => '7', 'name' => 'BET', 'callsign' => 'BET', 'channel' => '329', 'country' => 'us'],
        ]);
    }

    public function test_matcher_tiers_and_tuned_rules(): void
    {
        $m = $this->matcher();
        $this->assertSame(['1', 'callsign'], $this->hit($m->matchOne('CO | Denver | ABC KMGH', 'ABCKMGH.us', 'US-LOCALS')));
        $this->assertSame(['2', 'exact'], $this->hit($m->matchOne('US: AMC (EAST)', 'AMC.us', 'US-ENTERTAINMENT')));
        $this->assertSame(['3', 'exact'], $this->hit($m->matchOne('US: AMC WEST', 'AMCWest.us', 'US-ENTERTAINMENT')), 'west feed preferred');
        $this->assertSame(['4', 'exact'], $this->hit($m->matchOne('CA-S: SPORTSNET ONTARIO', 'SportsnetOntario.ca', 'CA-SPORTS')));
        $this->assertSame(['5', 'exact'], $this->hit($m->matchOne('US-S: FOX SPORTS 1', 'FoxSports1.us', 'US-SPORTS')), 'alias fs1');
        $this->assertSame(['6', 'exact'], $this->hit($m->matchOne('CA: DISCOVERY', 'Discovery.ca', 'CANADA')), 'US station as Canadian fallback');
        $this->assertNull($m->matchOne('CAR: BET', 'BET.car', 'CARIBBEAN'), 'Caribbean is not Canada');
        $this->assertNull($m->matchOne('FR: TF1', 'TF1.fr', 'FRANCE'), 'unknown countries are never matched');
    }

    public function test_matcher_ignores_placeholder_ids_and_excluded_groups(): void
    {
        $chs = [];
        foreach (['A', 'B', 'C', 'D', 'E'] as $n) {
            $chs[] = ['tvg_id' => 'LogoTV.us', 'name' => "US: Show {$n}", 'group_title' => 'US'];
        }
        $chs[] = ['tvg_id' => 'AMC.us', 'name' => 'US: AMC', 'group_title' => 'US-ENTERTAINMENT'];
        $chs[] = ['tvg_id' => 'ABCKMGH.us', 'name' => 'CO | Denver | ABC KMGH', 'group_title' => 'US-LOCALS'];

        $out = $this->matcher()->matchAll($chs, ['us-locals']);

        $this->assertSame(['AMC.us'], array_keys($out));
        $this->assertSame(['LogoTV.us'], Matcher::placeholders($chs));
    }

    private function hit(?array $m): ?array
    {
        return $m ? [(string) $m['station']['station_id'], $m['tier']] : null;
    }
}
