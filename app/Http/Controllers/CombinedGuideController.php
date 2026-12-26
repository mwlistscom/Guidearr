<?php

namespace App\Http\Controllers;

use App\Models\FeedQueue;
use App\Models\Provider;
use App\Services\CombinedGuide\Builder;
use App\Services\ProviderStore;
use App\Services\SchedulesDirect\Importer as SdImporter;
use App\Support\SdAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use PDO;

/**
 * The Combined guide editor: its sources (in order, each with an optional rule), the channels and
 * where each one's listings come from, manual choices, and excluded groups. Every change queues a
 * rebuild, which reads only stored data.
 */
class CombinedGuideController extends Controller
{
    private function db(Provider $provider): PDO
    {
        abort_unless($provider->user_id === Auth::id(), 403);
        abort_unless($provider->type === 'combined', 404);
        $db = (new ProviderStore($provider->id))->pdo();
        Builder::ensureTables($db);

        return $db;
    }

    /** Providers this user may use as sources. */
    private function candidates(): Collection
    {
        return Provider::where('user_id', Auth::id())->whereIn('type', Builder::SOURCE_TYPES)->orderBy('name')->get()
            ->filter(fn (Provider $p) => $p->type !== 'schedulesdirect' || SdAccess::allows($p->user_id))->values();
    }

    public function page(Provider $provider)
    {
        $this->db($provider);
        $provider->forceFill(['last_touch_at' => now()])->save();

        return view('providers.combined', ['provider' => $provider]);
    }

    public function data(Provider $provider)
    {
        $db = $this->db($provider);
        $sources = Builder::sources($db);
        $names = Provider::whereIn('id', array_column($sources, 'id'))->get()->keyBy('id');

        // Each source's channels, for labels and for picking one by hand.
        $options = [];
        foreach ($sources as $s) {
            $p = $names[$s['id']] ?? null;
            if (! $p || ! ProviderStore::exists($p->id) || ($p->type === 'schedulesdirect' && ! SdAccess::allows($p->user_id))) {
                continue;
            }
            $sdb = (new ProviderStore($p->id))->pdo();
            if ($p->type === 'schedulesdirect') {
                SdImporter::ensureTables($sdb);
                foreach ($sdb->query('SELECT station_id, name, callsign, lineup, channel FROM sd_stations ORDER BY pos, rowid') as $r) {
                    $options[$p->id][$r['station_id']] ??= "{$r['name']} ({$r['callsign']}) · {$r['lineup']} {$r['channel']}";
                }
            } else {
                [$byId] = Builder::xmltvIndex($sdb);
                $labels = [];
                foreach ((new ProviderStore($p->id))->guideChannelsForIds(array_values($byId)) as $gc) {
                    $labels[$gc['tvg_id']] = $gc['display_name'];
                }
                foreach ($byId as $id) {
                    $options[$p->id][$id] = ($labels[$id] ?? $id)." · {$id}";
                }
            }
        }

        $map = [];
        foreach ($db->query('SELECT tvg_id, src, ref, tier, score, manual FROM cg_map') as $r) {
            $map[$r['tvg_id']] = $r;
        }
        $rows = [];
        foreach (Builder::targets($provider)['channels'] as $c) {
            if (isset($rows[$c['tvg_id']])) {
                $rows[$c['tvg_id']]['copies']++;

                continue;
            }
            $m = $map[$c['tvg_id']] ?? null;
            $rows[$c['tvg_id']] = [
                'tvg_id' => $c['tvg_id'], 'name' => $c['name'], 'group' => $c['group_title'], 'copies' => 1,
                'src' => $m && $m['src'] ? (int) $m['src'] : null, 'ref' => $m['ref'] ?? null,
                'tier' => $m ? ((int) $m['manual'] ? 'manual' : $m['tier']) : null, 'score' => $m['score'] ?? null,
            ];
        }

        return response()->json([
            'rows' => array_values($rows),
            'sources' => array_map(fn ($s) => $s + ['name' => $names[$s['id']]->name ?? "#{$s['id']} (missing)",
                'type' => $names[$s['id']]->type ?? ''], $sources),
            'candidates' => $this->candidates()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'type' => $p->type])->values(),
            'options' => $options,
            'exclude_groups' => implode("\n", Builder::excludedGroups($db)),
            'groups' => Builder::baseGroups($provider),
            'base_provider_id' => Builder::base($provider, $db)?->id,
            'bases' => Provider::where('user_id', Auth::id())->whereIn('type', Builder::BASE_TYPES)->orderBy('name')->get(['id', 'name', 'type']),
        ]);
    }

    /** mode: pin (a source channel or station), none (the channel's own guide), auto. */
    public function set(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate([
            'tvg_id' => ['required', 'string', 'max:255'],
            'mode' => ['required', 'in:pin,none,auto'],
            'src' => ['required_if:mode,pin', 'nullable', 'integer'],
            'ref' => ['required_if:mode,pin', 'nullable', 'string', 'max:255'],
        ]);
        if ($data['mode'] === 'auto') {
            $db->prepare('DELETE FROM cg_map WHERE tvg_id = ? AND manual = 1')->execute([$data['tvg_id']]);

            return response()->json(['ok' => true, 'message' => 'Back to automatic. '.$this->rebuild($provider)]);
        }
        $src = null;
        $ref = null;
        if ($data['mode'] === 'pin') {
            abort_unless(in_array((int) $data['src'], array_column(Builder::sources($db), 'id'), true), 422, 'That provider is not one of this guide’s sources.');
            $p = Provider::find((int) $data['src']);
            abort_unless($p && $p->user_id === Auth::id() && ProviderStore::exists($p->id), 422, 'That source is not available.');
            $sdb = (new ProviderStore($p->id))->pdo();
            if ($p->type === 'schedulesdirect') {
                abort_unless(SdAccess::allows($p->user_id), 403, 'Schedules Direct is not enabled for this account.');
                SdImporter::ensureTables($sdb);
                $st = $sdb->prepare('SELECT 1 FROM sd_stations WHERE station_id = ?');
            } else {
                $st = $sdb->prepare('SELECT 1 FROM guide_channels WHERE tvg_id = ?');
            }
            $st->execute([$data['ref']]);
            abort_unless((bool) $st->fetchColumn(), 422, 'That channel is not in the source.');
            [$src, $ref] = [$p->id, $data['ref']];
        }
        $db->prepare('INSERT INTO cg_map (tvg_id, src, ref, tier, score, manual) VALUES (?, ?, ?, \'manual\', NULL, 1)
            ON CONFLICT(tvg_id) DO UPDATE SET src = excluded.src, ref = excluded.ref, tier = \'manual\', score = NULL, manual = 1')
            ->execute([$data['tvg_id'], $src, $ref]);

        return response()->json(['ok' => true, 'message' => 'Saved. '.$this->rebuild($provider)]);
    }

    /** The ordered source list, each with an optional group list, name prefix and match-by-id flag. */
    public function sources(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate([
            'sources' => ['present', 'array', 'max:'.Builder::MAX_SOURCES],
            'sources.*.id' => ['required', 'integer'],
            'sources.*.groups' => ['nullable', 'string', 'max:2000'],
            'sources.*.prefix' => ['nullable', 'string', 'max:32'],
            'sources.*.by_id' => ['nullable', 'boolean'],
        ]);
        $allowed = $this->candidates()->keyBy('id');
        $out = [];
        foreach ($data['sources'] as $s) {
            $id = (int) $s['id'];
            abort_unless($allowed->has($id), 422, 'Sources must be your own Guide XML or Schedules Direct providers.');
            if (isset($out[$id])) {
                continue;
            }
            $out[$id] = [
                'id' => $id,
                'groups' => array_slice(array_values(array_unique(array_filter(array_map(
                    fn ($g) => mb_substr(trim($g), 0, 128), preg_split('/[\r\n,]+/', (string) ($s['groups'] ?? ''))
                )))), 0, 50),
                'prefix' => trim((string) ($s['prefix'] ?? '')),
                'by_id' => (bool) ($s['by_id'] ?? true),
            ];
        }
        Builder::setMeta($db, 'sources', json_encode(array_values($out)));

        return response()->json(['ok' => true, 'message' => 'Sources saved. '.$this->rebuild($provider)]);
    }

    /** The provider this guide is built for: its channels are matched and its groups are offered. */
    public function base(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate(['provider_id' => ['required', 'integer']]);
        $p = Provider::find((int) $data['provider_id']);
        abort_unless($p && $p->user_id === Auth::id() && in_array($p->type, Builder::BASE_TYPES, true), 422,
            'Choose one of your M3U, Xtream or manual providers.');
        Builder::setMeta($db, 'base_provider_id', (string) $p->id);

        return response()->json(['ok' => true, 'message' => "Built for '{$p->name}'. ".$this->rebuild($provider)]);
    }

    public function settings(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate(['exclude_groups' => ['nullable', 'string', 'max:4000']]);
        $groups = array_slice(array_values(array_unique(array_filter(array_map(
            fn ($g) => mb_substr(trim($g), 0, 128), preg_split('/[\r\n,]+/', (string) ($data['exclude_groups'] ?? ''))
        )))), 0, 200);
        Builder::setMeta($db, 'exclude_groups', implode("\n", $groups));

        return response()->json(['ok' => true, 'message' => 'Saved. '.$this->rebuild($provider)]);
    }

    public function recheck(Provider $provider)
    {
        $this->db($provider);

        return response()->json(['ok' => true, 'message' => $this->rebuild($provider)]);
    }

    /** Builds read only stored data, and repeated changes collapse into one queued run. */
    private function rebuild(Provider $provider): string
    {
        $provider->forceFill(['last_touch_at' => now()])->save();
        if (! $provider->enabled) {
            return 'It applies when the guide is enabled and next refreshed.';
        }
        $job = FeedQueue::enqueue($provider);

        return $job->state === 'running'
            ? 'A rebuild is already running; this applies on the next one.'
            : 'Rebuilding now; reload in a minute to see the result.';
    }
}
