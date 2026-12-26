<?php

namespace App\Services;

use App\Support\GuideFile;
use App\Support\Utf8;
use XMLReader;

/**
 * Streaming XMLTV parser. Reads <channel> and <programme> elements one at a time via XMLReader,
 * and reads each of those node by node too, keeping only the fields the guide stores.
 *
 * Guide URLs are user-supplied, so everything here is bounded no matter what the file holds:
 *  - the file must be plain XML: compressed input is refused, because libxml would otherwise
 *    inflate it on the fly with no limit (see GuideFile::inflate for the capped path);
 *  - an element is never expanded into a DOM. libxml allocates outside PHP's memory_limit, so a
 *    single <programme> with millions of children used to be able to exhaust the host. Past
 *    MAX_NODES nodes an element is skipped, drained without being kept;
 *  - each text field keeps at most MAX_TEXT bytes, and libxml's own 10 MB text-node limit stays
 *    on (no LIBXML_PARSEHUGE);
 *  - no network, no entity substitution, no DTD loading.
 */
class XmltvParser
{
    /** XML nodes allowed inside one <channel> or <programme> before it is skipped. */
    public const MAX_NODES = 2000;

    /** Bytes kept per text field (a description longer than this is cut). */
    public const MAX_TEXT = 65536;

    /** Categories, and episode-num systems, kept per programme. */
    public const MAX_LIST = 8;

    /** Programme flag elements kept (present = set; previously-shown keeps its start date). */
    private const FLAGS = ['new' => 1, 'live' => 1, 'premiere' => 1, 'last-chance' => 1, 'previously-shown' => 1];

    /**
     * Status markers some providers append to titles ("Inside Edition  ᴺᵉʷ"), mapped to the flag they
     * stand for. They come off the title and become real flags, so players show their own badge.
     */
    private const TITLE_MARKERS = ['ᴺᵉʷ' => 'new', 'ᴸᶦᵛᵉ' => 'live', 'ᴸᴵⱽᴱ' => 'live', 'ᴺᴱᵂ' => 'new'];

    /**
     * @param  callable  $onChannel  fn(array{tvg_id,display_name,icon})
     * @param  callable  $onProgramme  fn(array{tvg_id,start,stop,timeshift,title,sub_title,desc,category,episode_num,icon,year,rating,info})
     * @param  int|null  $minStop  drop programmes whose stop is before this unix time (e.g. now-6h)
     * @param  int|null  $maxStart  drop programmes that start after this unix time (the guide horizon)
     * @return array{channels:int,programmes:int,skipped:int}
     */
    public static function stream(string $path, callable $onChannel, callable $onProgramme, ?int $minStop = null, ?int $maxStart = null): array
    {
        if (! self::isPlainText($path)) {
            throw new \RuntimeException('XMLTV file is compressed or binary; decompress it with GuideFile::inflate() first.');
        }

        $r = new XMLReader;
        if (! @$r->open($path, null, LIBXML_NONET)) {
            throw new \RuntimeException('Could not open XMLTV file: '.$path);
        }

        $channels = 0;
        $programmes = 0;
        $skipped = 0;
        $errors = 0;

        try {
            while (@$r->read()) {
                if ($r->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                // Process to the end even if individual nodes are malformed: each node is guarded,
                // readElement() always leaves the cursor past the element, and we bail only after
                // a flood of errors.
                try {
                    if ($r->name === 'channel') {
                        $e = self::readElement($r, ['id']);
                        if ($e === null) {
                            $skipped++;

                            continue;
                        }
                        $c = self::channel($e);
                        if ($c['tvg_id'] !== '') {
                            $onChannel($c);
                            $channels++;
                        }
                    } elseif ($r->name === 'programme') {
                        $e = self::readElement($r, ['start', 'stop', 'channel']);
                        if ($e === null) {
                            $skipped++;

                            continue;
                        }
                        $p = self::programme($e);
                        if ($p['tvg_id'] !== ''
                            && ($minStop === null || $p['stop'] >= $minStop)
                            && ($maxStart === null || $p['start'] <= $maxStart)) {
                            $onProgramme($p);
                            $programmes++;
                        }
                    }
                } catch (\Throwable $e) {
                    if (++$errors > 100) {
                        break;
                    }
                }
            }
        } finally {
            $r->close();
        }

        return ['channels' => $channels, 'programmes' => $programmes, 'skipped' => $skipped];
    }

    /**
     * Cheap up-front guard: many providers hand back an HTML login/error page or junk
     * instead of XMLTV. Sniff the first bytes and reject anything that looks like a web
     * page so we never feed garbage into the parser (mirrors the rockmym3u reference).
     */
    public static function looksLikeXml(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if (! $h) {
            return false;
        }
        $head = (string) fread($h, 512);
        fclose($h);
        $head = ltrim($head, "\xEF\xBB\xBF \t\r\n");      // strip BOM/whitespace
        $low = strtolower($head);
        if (str_contains($low, '<!doctype html') || str_contains($low, '<html')) {
            return false;
        }

        return str_contains($low, '<?xml') || str_contains($low, '<tv');
    }

    /** The file starts (after any BOM and whitespace) with '<': not gzip, xz or other binary. */
    private static function isPlainText(string $path): bool
    {
        if (GuideFile::isGzip($path)) {
            return false;
        }
        $h = @fopen($path, 'rb');
        if (! $h) {
            return false;
        }
        $head = ltrim((string) fread($h, 512), "\xEF\xBB\xBF \t\r\n");
        fclose($h);

        return $head === '' || $head[0] === '<';
    }

    /**
     * Read the element under the cursor to its end, one node at a time, keeping its attributes,
     * the direct text of each child (first non-empty one per name, at most MAX_TEXT bytes), the
     * first <icon src> and the first <rating><value>, every <category> (up to MAX_LIST), every
     * <episode-num> by system (up to MAX_LIST), and the presence of the flag elements. Returns null
     * when the element holds more than MAX_NODES nodes; the cursor is past the element either way.
     *
     * @param  list<string>  $attrNames
     * @return array{attrs: array<string,string>, text: array<string,string>, icon: string, rating: string,
     *               cats: list<string>, eps: array<string,string>, flags: array<string,string>}|null
     */
    private static function readElement(XMLReader $r, array $attrNames): ?array
    {
        $out = ['attrs' => [], 'text' => [], 'icon' => '', 'rating' => '', 'cats' => [], 'eps' => [], 'flags' => []];
        foreach ($attrNames as $a) {
            $out['attrs'][$a] = (string) $r->getAttribute($a);
        }
        if ($r->isEmptyElement) {
            return $out;
        }

        $depth = $r->depth;
        $nodes = 0;
        $child = null;      // name of the child element whose text is being collected
        $childSystem = '';  // its system="" attribute (episode-num)
        $buf = '';
        $inValue = false;   // inside <rating><value>
        $ratingBuf = '';

        while (@$r->read()) {
            $type = $r->nodeType;
            if ($type === XMLReader::END_ELEMENT && $r->depth === $depth) {
                return $nodes > self::MAX_NODES ? null : $out;
            }
            if (++$nodes > self::MAX_NODES) {
                continue;   // too big: drain to the end without keeping anything
            }

            $rel = $r->depth - $depth;
            if ($type === XMLReader::ELEMENT) {
                if ($rel === 1) {
                    $name = $r->localName;
                    if ($name === 'icon' && $out['icon'] === '') {
                        $out['icon'] = trim((string) $r->getAttribute('src'));
                    }
                    if (isset(self::FLAGS[$name])) {
                        $out['flags'][$name] = $name === 'previously-shown'
                            ? substr(preg_replace('/\D/', '', (string) $r->getAttribute('start')), 0, 14)
                            : '1';
                    }
                    $multi = $name === 'category' || $name === 'episode-num';
                    $child = ($r->isEmptyElement || (! $multi && isset($out['text'][$name]))) ? null : $name;
                    $childSystem = $name === 'episode-num' ? substr(trim((string) $r->getAttribute('system')), 0, 32) : '';
                    $buf = '';
                    $ratingBuf = '';
                } elseif ($rel === 2 && $child === 'rating' && $r->localName === 'value') {
                    $inValue = ! $r->isEmptyElement;
                }
            } elseif ($type === XMLReader::TEXT || $type === XMLReader::CDATA
                || $type === XMLReader::WHITESPACE || $type === XMLReader::SIGNIFICANT_WHITESPACE) {
                if ($child !== null && $child !== 'rating' && $rel === 2) {
                    $buf .= substr($r->value, 0, max(0, self::MAX_TEXT - strlen($buf)));
                } elseif ($inValue && $rel === 3) {
                    $ratingBuf .= substr($r->value, 0, max(0, 256 - strlen($ratingBuf)));
                }
            } elseif ($type === XMLReader::END_ELEMENT) {
                if ($rel === 1 && $child !== null) {
                    if ($child === 'rating') {
                        if ($out['rating'] === '' && trim($ratingBuf) !== '') {
                            $out['rating'] = $ratingBuf;
                        }
                    } elseif (trim($buf) !== '') {
                        $out['text'][$child] ??= $buf;
                        $v = trim($buf);
                        if ($child === 'category' && count($out['cats']) < self::MAX_LIST && ! in_array($v, $out['cats'], true)) {
                            $out['cats'][] = substr($v, 0, 128);
                        } elseif ($child === 'episode-num' && count($out['eps']) < self::MAX_LIST) {
                            $out['eps'][$childSystem] ??= substr($v, 0, 64);
                        }
                    }
                    $child = null;
                } elseif ($rel === 2) {
                    $inValue = false;
                }
            }
        }

        return null;    // document ended inside the element: truncated, skip it
    }

    private static function channel(array $e): array
    {
        $tvg = trim($e['attrs']['id'] ?? '');
        $name = trim($e['text']['display-name'] ?? '');
        if ($name === '') {
            $name = $tvg;
        }

        return [
            'tvg_id' => Utf8::cut($tvg, 125),
            'display_name' => Utf8::cut($name, 256),
            'icon' => $e['icon'],
        ];
    }

    private static function programme(array $e): array
    {
        $startRaw = $e['attrs']['start'] ?? '';
        $stopRaw = $e['attrs']['stop'] ?? '';

        $timeshift = '+0000';
        $sp = explode(' ', trim($stopRaw), 2);
        if (isset($sp[1]) && $sp[1] !== '') {
            $timeshift = $sp[1];
        }

        $t = $e['text'];
        $title = trim($t['title'] ?? '');
        $flags = $e['flags'];
        do {
            $before = $title;
            foreach (self::TITLE_MARKERS as $mark => $flag) {
                if (str_ends_with($title, $mark)) {
                    $title = rtrim(substr($title, 0, -strlen($mark)));
                    $flags[$flag] ??= '1';
                }
            }
        } while ($title !== $before && $title !== '');

        return [
            'tvg_id' => substr(trim($e['attrs']['channel'] ?? ''), 0, 125),
            'start' => self::ts($startRaw),
            'stop' => self::ts($stopRaw),
            'timeshift' => $timeshift,
            'title' => substr($title, 0, 512),
            'sub_title' => substr(trim($t['sub-title'] ?? ''), 0, 512),
            'desc' => $t['desc'] ?? '',
            'category' => substr(trim($t['category'] ?? ''), 0, 128),
            'episode_num' => substr(trim($t['episode-num'] ?? ''), 0, 64),
            'icon' => $e['icon'],
            'year' => substr(trim($t['date'] ?? ''), 0, 8),
            'rating' => substr(trim($e['rating']), 0, 32),
            'info' => self::info($e['cats'], $e['eps'], $flags),
        ];
    }

    /**
     * The extras beyond the fixed columns, as compact JSON in the guide's `info` column (null when there
     * are none): c = every category, e = episode numbers by system, f = flags. Read back by guideInfo().
     */
    private static function info(array $cats, array $eps, array $flags): ?string
    {
        $info = array_filter(['c' => count($cats) > 1 ? $cats : [], 'e' => $eps, 'f' => $flags]);

        return $info ? json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
    }

    /** @return array{c: list<string>, e: array<string,string>, f: array<string,string>} decoded `info`, tolerant of junk */
    public static function guideInfo(?string $json): array
    {
        $d = $json ? json_decode($json, true) : null;
        $d = is_array($d) ? $d : [];

        return [
            'c' => array_values(array_filter((array) ($d['c'] ?? []), 'is_string')),
            'e' => array_filter((array) ($d['e'] ?? []), 'is_string'),
            'f' => array_filter((array) ($d['f'] ?? []), 'is_string'),
        ];
    }

    /** "20151219020000 +0000" (offset optional) -> UTC unix timestamp. */
    public static function ts(string $s): int
    {
        $s = trim($s);
        if ($s === '') {
            return 0;
        }
        $parts = explode(' ', $s, 2);
        $t = substr(str_pad($parts[0], 14, '0'), 0, 14);
        $tz = isset($parts[1]) && $parts[1] !== '' ? str_replace(' ', '', $parts[1]) : '+0000';

        $dt = \DateTimeImmutable::createFromFormat('YmdHisO', $t.$tz)
            ?: \DateTimeImmutable::createFromFormat('YmdHis', $t, new \DateTimeZone('UTC'));

        return $dt ? $dt->getTimestamp() : 0;
    }
}
