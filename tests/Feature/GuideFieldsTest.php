<?php

namespace Tests\Feature;

use App\Models\Playlist;
use App\Models\Provider;
use App\Models\User;
use App\Services\PlaylistStore;
use App\Services\ProviderStore;
use App\Services\XmltvParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The EPG used to serve only title and desc per programme. These pin the rest: episode title, date,
 * every category, image, every episode-num system, rating, and the new/live/premiere/previously-shown
 * flags, from the parser through the store to the served XMLTV.
 */
class GuideFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const START = '20991231100000 +0000';

    private const STOP = '20991231110000 +0000';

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
    }

    /** Parse $programmes (XMLTV <programme> elements for channel cnn.us) into a guide provider. */
    private function guideFrom(User $u, string $programmes): Provider
    {
        $gp = Provider::create(['user_id' => $u->id, 'name' => 'EPG', 'type' => 'xmltv', 'url' => 'http://h/epg.xml', 'enabled' => true, 'refresh_hour' => 2]);
        $path = storage_path("app/feeds/fields-{$gp->id}.xml");
        file_put_contents($path, '<?xml version="1.0" encoding="UTF-8"?><tv><channel id="cnn.us"><display-name>CNN</display-name></channel>'.$programmes.'</tv>');
        $store = new ProviderStore($gp->id);
        $store->guideReloadBegin();
        XmltvParser::stream($path, fn ($c) => $store->guideChannel($c['tvg_id'], $c['display_name'], $c['icon']), fn ($p) => $store->guideProgramme($p));
        $store->guideReloadCommit();
        @unlink($path);

        return $gp;
    }

    private function servedProgrammes(User $u, Provider $guide): \SimpleXMLElement
    {
        $p = Provider::create(['user_id' => $u->id, 'name' => 'Src', 'type' => 'xtream', 'url' => 'http://h', 'enabled' => true, 'refresh_hour' => 2]);
        $s = new ProviderStore($p->id);
        $s->begin();
        $s->upsertChannel(['name' => 'CNN US', 'url' => 'http://h/cnn.ts', 'group' => 'NEWS', 'tvg_id' => 'cnn.us', 'tvg_name' => 'CNN', 'tvg_logo' => ''], 'v1');
        $s->commit();
        $s->begin();
        $s->upsertGroup('NEWS', $s->nextGroupOrder(), 'v1');
        $s->commit();
        $pl = Playlist::create(['user_id' => $u->id, 'name' => 'PL', 'cipher' => 'fieldsKey1234', 'channel_start' => 100, 'enabled' => true, 'guide_provider_id' => $guide->id]);
        $pl->providers()->sync([$p->id]);
        (new PlaylistStore($pl->id))->seedFromProvider($p->id, new ProviderStore($p->id));

        $body = $this->get('/epg?key=fieldsKey1234')->assertOk()->streamedContent();
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml, "served EPG is well-formed XML:\n".$body);

        return $xml;
    }

    private function names(\SimpleXMLElement $el): array
    {
        $out = [];
        foreach ($el->children() as $c) {
            $out[] = $c->getName();
        }

        return $out;
    }

    public function test_every_field_is_served_in_dtd_order(): void
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $guide = $this->guideFrom($u, '<programme start="'.self::START.'" stop="'.self::STOP.'" channel="cnn.us">'
            .'<title>Evening News</title><sub-title>Storm Watch</sub-title><desc>Weather &amp; more</desc>'
            .'<credits><actor>Ignored</actor></credits><date>20261226</date>'
            .'<category>News</category><category>Weather</category><category>News</category>'
            .'<icon src="https://img.example/p.jpg"/>'
            .'<episode-num system="xmltv_ns">2025.343.</episode-num><episode-num system="onscreen">S2026E344</episode-num>'
            .'<episode-num system="dd_progid">EP012345670344</episode-num>'
            .'<previously-shown start="20261201"/><premiere>Series premiere</premiere><new/>'
            .'<rating system="VCHIP"><value>TV-PG</value></rating><live/>'
            .'</programme>');

        $p = $this->servedProgrammes($u, $guide)->programme[0];

        $this->assertSame(['title', 'sub-title', 'desc', 'date', 'category', 'category', 'icon', 'episode-num', 'episode-num',
            'episode-num', 'previously-shown', 'premiere', 'new', 'rating', 'live'], $this->names($p));
        $this->assertSame('Storm Watch', (string) $p->{'sub-title'});
        $this->assertSame('Weather & more', (string) $p->desc);
        $this->assertSame('20261226', (string) $p->date);
        $this->assertSame(['News', 'Weather'], array_map('strval', iterator_to_array($p->category, false)));
        $this->assertSame('https://img.example/p.jpg', (string) $p->icon['src']);
        $eps = [];
        foreach ($p->{'episode-num'} as $e) {
            $eps[(string) $e['system']] = (string) $e;
        }
        $this->assertSame(['xmltv_ns' => '2025.343.', 'onscreen' => 'S2026E344', 'dd_progid' => 'EP012345670344'], $eps);
        $this->assertSame('20261201', (string) $p->{'previously-shown'}['start']);
        $this->assertSame('TV-PG', (string) $p->rating->value);
    }

    public function test_title_status_markers_become_flags(): void
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $guide = $this->guideFrom($u,
            '<programme start="'.self::START.'" stop="'.self::STOP.'" channel="cnn.us"><title>Inside Edition  ᴺᵉʷ</title></programme>'
            .'<programme start="20991231110000 +0000" stop="20991231120000 +0000" channel="cnn.us"><title>Bengals @ Colts ᴺᵉʷ ᴸᶦᵛᵉ</title></programme>');

        $ps = $this->servedProgrammes($u, $guide)->programme;

        $this->assertSame('Inside Edition', (string) $ps[0]->title);
        $this->assertSame(['title', 'new'], $this->names($ps[0]));
        $this->assertSame('Bengals @ Colts', (string) $ps[1]->title);
        $this->assertSame(['title', 'new', 'live'], $this->names($ps[1]));
    }

    public function test_rows_stored_before_this_change_still_serve_their_columns(): void
    {
        // A store written by an older version: no `info`, one category and one episode number in columns.
        $u = User::factory()->create(['email_verified_at' => now()]);
        $gp = Provider::create(['user_id' => $u->id, 'name' => 'EPG', 'type' => 'xmltv', 'url' => 'http://h/epg.xml', 'enabled' => true, 'refresh_hour' => 2]);
        $gs = new ProviderStore($gp->id);
        $gs->guideReloadBegin();
        $gs->guideChannel('cnn.us', 'CNN', '');
        $gs->guideProgramme(['tvg_id' => 'cnn.us', 'start' => 4102444800, 'stop' => 4102448400, 'timeshift' => '+0000', 'title' => 'Old Show',
            'sub_title' => '', 'desc' => '', 'category' => 'Drama', 'episode_num' => '1.4.', 'icon' => 'javascript:alert(1)', 'year' => '2001',
            'rating' => '', 'info' => null]);
        $gs->guideReloadCommit();

        $p = $this->servedProgrammes($u, $gp)->programme[0];

        $this->assertSame(['title', 'date', 'category', 'episode-num'], $this->names($p), 'a non-http icon is not served');
        $this->assertSame('xmltv_ns', (string) $p->{'episode-num'}['system']);
    }

    public function test_control_characters_in_guide_text_never_break_the_xml(): void
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $gp = Provider::create(['user_id' => $u->id, 'name' => 'EPG', 'type' => 'xmltv', 'url' => 'http://h/epg.xml', 'enabled' => true, 'refresh_hour' => 2]);
        $gs = new ProviderStore($gp->id);
        $gs->guideReloadBegin();
        $gs->guideChannel('cnn.us', 'CNN', '');
        $gs->guideProgramme(['tvg_id' => 'cnn.us', 'start' => 4102444800, 'stop' => 4102448400, 'timeshift' => '+0000', 'title' => "Bad\x01Title",
            'sub_title' => "Sub\x0B", 'desc' => "Line\x00one", 'category' => "C\x1F", 'episode_num' => '', 'icon' => '', 'year' => '',
            'rating' => '', 'info' => '{"f":{"new":"1"},"c":["A\u0002","B"]}']);
        $gs->guideReloadCommit();

        $p = $this->servedProgrammes($u, $gp)->programme[0];   // asserts well-formed

        $this->assertSame('BadTitle', (string) $p->title);
        $this->assertSame('Lineone', (string) $p->desc);
        $this->assertSame(['A', 'B'], array_map('strval', iterator_to_array($p->category, false)));
    }
}
