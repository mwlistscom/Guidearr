<?php

namespace App\Http\Controllers;

use App\Models\FeedQueue;
use App\Models\Provider;
use App\Services\ProviderStore;
use App\Services\SchedulesDirect\Importer;
use App\Support\SdAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PDO;

/**
 * The Schedules Direct matches page: which of the playlist channels got which station, and how.
 * Automatic matches are recalculated on every refresh and on "Re-check"; a manual choice (a station,
 * or "keep its own guide") is stored as manual and never overwritten.
 */
class SdMatchController extends Controller
{
    private function db(Provider $provider): PDO
    {
        abort_unless($provider->user_id === Auth::id(), 403);
        abort_unless($provider->type === 'schedulesdirect', 404);
        abort_unless(SdAccess::allows(Auth::id()), 403, 'Schedules Direct is not enabled for this account.');
        $db = (new ProviderStore($provider->id))->pdo();
        Importer::ensureTables($db);

        return $db;
    }

    public function page(Provider $provider)
    {
        $this->db($provider);

        return view('providers.sd-matches', ['provider' => $provider]);
    }

    public function data(Provider $provider)
    {
        $db = $this->db($provider);
        $stations = [];
        foreach ($db->query('SELECT station_id, name, callsign, lineup, channel FROM sd_stations ORDER BY pos, rowid') as $r) {
            $stations[$r['station_id']] ??= $r;
        }
        $map = [];
        foreach ($db->query('SELECT tvg_id, station_id, tier, score, manual FROM sd_map') as $r) {
            $map[$r['tvg_id']] = $r;
        }
        $rows = [];
        foreach (Importer::targets($provider)['channels'] as $c) {
            if (isset($rows[$c['tvg_id']])) {
                $rows[$c['tvg_id']]['copies']++;

                continue;
            }
            $m = $map[$c['tvg_id']] ?? null;
            $rows[$c['tvg_id']] = [
                'tvg_id' => $c['tvg_id'], 'name' => $c['name'], 'group' => $c['group_title'], 'copies' => 1,
                'station_id' => $m['station_id'] ?? null, 'tier' => $m ? ((int) $m['manual'] ? 'manual' : $m['tier']) : null,
                'score' => $m['score'] ?? null,
            ];
        }

        return response()->json([
            'rows' => array_values($rows),
            'stations' => array_values($stations),
            'exclude_groups' => implode("\n", Importer::excludedGroups($db)),
        ]);
    }

    /** mode: station (pin a station), none (keep the channel's own guide), auto (back to automatic). */
    public function set(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate([
            'tvg_id' => ['required', 'string', 'max:255'],
            'mode' => ['required', 'in:station,none,auto'],
            'station_id' => ['required_if:mode,station', 'nullable', 'string', 'max:32'],
        ]);
        if ($data['mode'] === 'auto') {
            $db->prepare('DELETE FROM sd_map WHERE tvg_id = ? AND manual = 1')->execute([$data['tvg_id']]);

            return response()->json(['ok' => true, 'message' => 'Back to automatic. '.$this->queueRecheck($provider)]);
        }
        $sid = null;
        if ($data['mode'] === 'station') {
            $st = $db->prepare('SELECT 1 FROM sd_stations WHERE station_id = ?');
            $st->execute([$data['station_id']]);
            abort_unless((bool) $st->fetchColumn(), 422, 'That station is not in your Schedules Direct lineups.');
            $sid = $data['station_id'];
        }
        $db->prepare('INSERT INTO sd_map (tvg_id, station_id, tier, score, manual) VALUES (?, ?, \'manual\', NULL, 1)
            ON CONFLICT(tvg_id) DO UPDATE SET station_id = excluded.station_id, tier = \'manual\', score = NULL, manual = 1')
            ->execute([$data['tvg_id'], $sid]);

        return response()->json(['ok' => true, 'message' => 'Saved. '.$this->queueRecheck($provider)]);
    }

    /**
     * Apply a change straight away. A re-check outside the daily download window sends nothing to
     * Schedules Direct (Importer::downloadDue()), and repeated clicks collapse into one queued run.
     */
    private function queueRecheck(Provider $provider): string
    {
        if (! $provider->enabled || (string) $provider->password === '') {
            return 'It applies when the provider is next refreshed.';
        }
        $job = FeedQueue::enqueue($provider);

        return $job->state === 'running'
            ? 'A re-check is already running; this applies on the next one.'
            : 'Re-checking now; reload in a minute to see the result.';
    }

    public function recheck(Provider $provider)
    {
        $this->db($provider);
        abort_if((string) $provider->password === '', 422, 'Re-enter your Schedules Direct password (Edit) first.');
        $provider->forceFill(['last_touch_at' => now()])->save();
        $job = FeedQueue::enqueue($provider);

        return response()->json(['msgid' => $job->msgid, 'message' => 'Re-check queued.']);
    }

    public function settings(Request $request, Provider $provider)
    {
        $db = $this->db($provider);
        $data = $request->validate(['exclude_groups' => ['nullable', 'string', 'max:4000']]);
        $groups = array_slice(array_values(array_unique(array_filter(array_map(
            fn ($g) => mb_substr(trim($g), 0, 128), preg_split('/[\r\n,]+/', (string) ($data['exclude_groups'] ?? ''))
        )))), 0, 200);
        Importer::setMeta($db, 'exclude_groups', implode("\n", $groups));

        return response()->json(['ok' => true, 'message' => 'Saved. '.$this->queueRecheck($provider)]);
    }
}
