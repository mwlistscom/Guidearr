<?php

namespace App\Services;

use App\Models\Playlist;

/**
 * A playlist's channels as served: its enabled, undeleted rows in order, with the user's overrides
 * (name, tvg-id, logo…) over the provider's values. Shared by the m3u/EPG endpoints and the
 * Schedules Direct matcher, so both see exactly the same channels.
 */
class PlaylistChannels
{
    /** @return list<array{name:string,url:string,tvg_id:string,tvg_name:string,tvg_logo:string,group_title:string,provider_id:int}> */
    public static function effective(Playlist $playlist): array
    {
        $store = new PlaylistStore($playlist->id);
        $rows = $store->allForServe();

        $byProvider = [];
        foreach ($rows as $r) {
            if ((int) $r['provider_id'] > 0) {
                $byProvider[(int) $r['provider_id']][] = (int) $r['channel_id'];
            }
        }
        $data = [];
        foreach ($byProvider as $pid => $ids) {
            $data[$pid] = ProviderStore::exists($pid) ? (new ProviderStore($pid))->channelsByIds($ids) : [];
        }

        $out = [];
        foreach ($rows as $r) {
            $pid = (int) $r['provider_id'];
            $src = $pid > 0 ? ($data[$pid][(int) $r['channel_id']] ?? null) : null;
            if ($pid > 0 && $src === null) {
                continue;
            } // pointer to a channel the provider no longer has
            $pick = function (string $k) use ($r, $src) {
                $v = $r[$k] ?? '';

                return ($v !== '' && $v !== null) ? $v : ($src[$k] ?? '');
            };
            $out[] = [
                'name' => (string) $pick('name'),
                'url' => (string) $pick('url'),
                'tvg_id' => (string) $pick('tvg_id'),
                'tvg_name' => (string) $pick('tvg_name'),
                'tvg_logo' => (string) $pick('tvg_logo'),
                'group_title' => (string) ($r['group_title'] ?? ''),
                'provider_id' => $pid,
            ];
        }

        return $out;
    }
}
