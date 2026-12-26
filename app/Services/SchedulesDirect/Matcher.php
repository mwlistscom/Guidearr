<?php

namespace App\Services\SchedulesDirect;

/**
 * Matches playlist channels to Schedules Direct stations. A port of the matcher that was tuned by
 * hand against a 6,662-channel provider; each rule below fixed a real mismatch.
 *
 * Tiers, strongest first:
 *   callsign  a K/W/C call sign in the channel name or tvg-id equals the station call sign's first 4 letters
 *   exact     the normalised name, or the tvg-id's base, equals a normalised station name or call sign
 *             (same country first, then US <-> Canada)
 *   review    best similarity >= 0.92 against same-country station names, with identical digit lists
 *
 * Several channels often share one tvg-id (HD/SD/backup copies); each tvg-id gets the station with the
 * most weighted votes (callsign 3, exact 2, review 1). A tvg-id shared by many differently named
 * channels is a provider placeholder, not an identity, and is never matched.
 */
class Matcher
{
    public const WEIGHT = ['callsign' => 3, 'exact' => 2, 'review' => 1];

    private const NOISE = '/\b(hd|fhd|uhd|4k|sd|hevc|h265|tv|channel|network|the|east|west|pacific|feed|us|ca|canada|uk|backup|raw|vip|live)\b/';

    private const ALIAS = ['foxsports1' => 'fs1', 'foxsports2' => 'fs2', 'abcnews' => 'abcnewslive', 'turnerclassicmovies' => 'tcm',
        'lifetimemovie' => 'lmn', 'espn8theocho' => 'espn8'];

    /** @var array<string, list<array>> */
    private array $byCall = [];

    /** @var array<string, list<array>> */
    private array $byNorm = [];

    /** @var array<string, list<array{0:string,1:array,2:string}>> country => [norm, station, digits] */
    private array $names = [];

    /**
     * @param  list<array{station_id:string,name:string,callsign:string,channel:string,country:string}>  $stations
     */
    public function __construct(array $stations)
    {
        foreach ($stations as $st) {
            $c = $st['country'];
            $call = strtoupper((string) $st['callsign']);
            if (preg_match('/^[CKW][A-Z]{3}/', $call)) {
                $this->byCall[$c.'|'.substr($call, 0, 4)][] = $st;
            }
            $variants = [self::norm($st['name']), self::norm($call), self::norm((string) preg_replace('/(CANHD|CAN|HDBO|HD|DT|SD)$/', '', $call))];
            if ($c === 'ca' && strlen($call) >= 5 && str_ends_with($call, 'C')) {
                $variants[] = self::norm(substr($call, 0, -1));
            }
            foreach (array_unique(array_filter($variants)) as $k) {
                $this->byNorm[$c.'|'.$k][] = $st;
            }
            $n = self::norm($st['name']);
            if ($n !== '') {
                $this->names[$c][] = [$n, $st, implode(',', self::digits($n))];
            }
        }
    }

    /** Country of a lineup id: USA-…, CAN-…, GBR-… */
    public static function lineupCountry(string $lineupId): string
    {
        return match (strtoupper(substr($lineupId, 0, 3))) {
            'USA' => 'us', 'CAN' => 'ca', 'GBR' => 'uk',
            default => strtolower(substr($lineupId, 0, 3)),
        };
    }

    public static function norm(?string $s): string
    {
        $s = str_replace(['&', '+'], ['and', 'plus'], strtolower((string) $s));
        $s = (string) preg_replace('/\(.*?\)/', ' ', $s);
        $s = (string) preg_replace(self::NOISE, ' ', $s);
        $s = (string) preg_replace('/[^a-z0-9]/', '', $s);

        return self::ALIAS[$s] ?? $s;
    }

    /** Strip provider prefixes: "US: ", "US-S: ", "CA (IG) ", "(GLB) ". */
    public static function clean(?string $name): string
    {
        $n = (string) preg_replace('/^\s*(?:[A-Z]{2}(?:-[A-Z]{1,2})?\s*[:|]|[A-Z]{2}\s+\([A-Z]+\))\s*/', '', (string) $name);

        return (string) preg_replace('/^\(\w+\)\s*/', '', $n);
    }

    public static function tvgBase(?string $t): string
    {
        $b = (string) preg_replace('/\.[a-z0-9]{2,3}$/', '', (string) $t);

        return (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $b);
    }

    public static function callsign(?string $name, ?string $tvg): ?string
    {
        if (preg_match('/-([CKW][A-Z]{3})(?:DT\d*)?\.(ca|us)$/', (string) $tvg, $m)) {
            return $m[1];
        }
        if (preg_match('/\|\s*(?:ABC|CBS|NBC|FOX|CW|PBS|MNT|MYTV|ION|IND|TELEMUNDO|UNIVISION|UNIMAS)\s+([KW][A-Z]{3})\b/i', (string) $name, $m)) {
            return strtoupper($m[1]);
        }
        if (preg_match('/^(?:ABC|CBS|NBC|FOX|CW|PBS)([KW][A-Z]{3})(?:DT\d*)?\.us$/', (string) $tvg, $m)) {
            return $m[1];
        }

        return null;
    }

    /** us / ca / uk from the tvg-id suffix, group or name prefix; null when unknown (never matched). */
    public static function country(?string $name, ?string $tvg, ?string $group): ?string
    {
        $t = strtolower((string) $tvg);
        $g = strtoupper((string) $group);
        $n = strtoupper((string) $name);
        if (str_ends_with($t, '.uk') || preg_match('/^UK(\b|-)/', $g) || preg_match('/^UK(-[A-Z]+)?\s*[:|(]/', $n)) {
            return 'uk';
        }
        // "CA(\b|-)" and not a bare "CA" prefix, so Caribbean ("CAR: …") stays out of Canada.
        if (str_ends_with($t, '.ca') || preg_match('/^CA(\b|-)/', $g) || preg_match('/^CA(-[A-Z]+)?\s*[:(]/', $n)) {
            return 'ca';
        }
        if (str_ends_with($t, '.us') || str_starts_with($g, 'US') || str_contains((string) $name, '|')) {
            return 'us';
        }

        return null;
    }

    private static function west(?string $s): bool
    {
        return (bool) preg_match('/\b(west|pacific|w)\b/', strtolower((string) $s));
    }

    private static function digits(string $s): array
    {
        preg_match_all('/\d+/', $s, $m);

        return $m[0];
    }

    /** Prefer the station whose East/West feed matches the channel, then the lowest channel number. */
    private static function pick(array $cands, string $name): array
    {
        $w = self::west($name);
        usort($cands, fn ($a, $b) => [self::west($a['name']) !== $w, str_pad((string) $a['channel'], 6, '0', STR_PAD_LEFT)]
            <=> [self::west($b['name']) !== $w, str_pad((string) $b['channel'], 6, '0', STR_PAD_LEFT)]);

        return $cands[0];
    }

    /**
     * Match one channel. @return array{station:array, tier:string, score:float}|null
     */
    public function matchOne(string $name, string $tvg, string $group, bool $placeholder = false): ?array
    {
        $c = self::country($name, $tvg, $group);
        if (! in_array($c, ['us', 'ca', 'uk'], true)) {
            return null;
        }
        $cs = self::callsign($name, $tvg);
        if ($cs && isset($this->byCall[$c.'|'.$cs])) {
            return ['station' => self::pick($this->byCall[$c.'|'.$cs], $name), 'tier' => 'callsign', 'score' => 1.0];
        }
        $keys = [self::norm(self::clean($name)), $placeholder ? '' : self::norm(self::tvgBase($tvg))];
        foreach (array_filter([$c, ['us' => 'ca', 'ca' => 'us'][$c] ?? null]) as $country) {
            foreach ($keys as $k) {
                if ($k !== '' && isset($this->byNorm[$country.'|'.$k])) {
                    return ['station' => self::pick($this->byNorm[$country.'|'.$k], $name), 'tier' => 'exact', 'score' => 1.0];
                }
            }
        }
        $key = $keys[0];
        if (strlen($key) < 4) {
            return null;
        }
        $digits = implode(',', self::digits($key));
        $len = strlen($key);
        $best = [0.0, null];
        foreach ($this->names[$c] ?? [] as [$k, $st, $d]) {
            // A ratio of 0.92 is out of reach when the lengths differ this much; skip the costly compare.
            if ($d !== $digits || abs(strlen($k) - $len) > 0.09 * ($len + strlen($k))) {
                continue;
            }
            similar_text($key, $k, $pct);
            if ($pct / 100 > $best[0]) {
                $best = [$pct / 100, $st];
            }
        }

        return $best[0] >= 0.92 ? ['station' => $best[1], 'tier' => 'review', 'score' => round($best[0], 3)] : null;
    }

    /**
     * Match a playlist's channels and vote per tvg-id.
     *
     * @param  list<array{tvg_id:string,name:string,group_title:string}>  $channels
     * @param  list<string>  $excludeGroups  groups never matched (their channels keep their own guide)
     * @return array<string, array{station_id:string, tier:string, score:float, name:string, group:string}>
     */
    public function matchAll(array $channels, array $excludeGroups = []): array
    {
        $exclude = array_flip(array_map('strtoupper', array_map('trim', $excludeGroups)));
        $namesPerTvg = [];
        foreach ($channels as $ch) {
            $namesPerTvg[$ch['tvg_id']][self::norm(self::clean($ch['name']))] = true;
        }
        $votes = [];
        $why = [];
        foreach ($channels as $ch) {
            $t = $ch['tvg_id'];
            if ($t === '' || count($namesPerTvg[$t]) >= 5 || isset($exclude[strtoupper(trim($ch['group_title']))])) {
                continue;
            }
            $m = $this->matchOne($ch['name'], $t, $ch['group_title']);
            if ($m === null) {
                continue;
            }
            $sid = (string) $m['station']['station_id'];
            $votes[$t][$sid] = ($votes[$t][$sid] ?? 0) + self::WEIGHT[$m['tier']];
            $prev = $why[$t][$sid] ?? null;
            if ($prev === null || self::WEIGHT[$m['tier']] > self::WEIGHT[$prev['tier']]) {
                $why[$t][$sid] = ['station_id' => $sid, 'tier' => $m['tier'], 'score' => $m['score'], 'name' => $ch['name'], 'group' => $ch['group_title']];
            }
        }
        $out = [];
        foreach ($votes as $t => $v) {
            arsort($v);
            $out[$t] = $why[$t][(string) array_key_first($v)];
        }

        return $out;
    }

    /** tvg-ids used by >= 5 differently named channels (provider placeholders). */
    public static function placeholders(array $channels): array
    {
        $names = [];
        foreach ($channels as $ch) {
            $names[$ch['tvg_id']][self::norm(self::clean($ch['name']))] = true;
        }

        return array_keys(array_filter($names, fn ($n, $t) => $t !== '' && count($n) >= 5, ARRAY_FILTER_USE_BOTH));
    }
}
