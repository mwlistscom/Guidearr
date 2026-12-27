<?php

namespace App\Services;

use App\Models\Provider;
use App\Support\GuideFile;
use App\Support\SharedDownload;

/**
 * Downloads an m3u provider's separate XMLTV/EPG URL and loads it into the
 * per-provider guide tables via the same atomic reload the Xtream importer uses.
 *
 * Mirrors the rockmym3u m3uguidedownload.php protections: streamed to disk
 * (never buffered), gzip files transparently decompressed, an HTML/garbage
 * guard before parsing, and a fault-tolerant sequential parse that runs to the
 * end even when individual nodes are malformed. A guide failure never fails the
 * channel ingest — channels are already in the store; we just log and skip.
 */
class M3uGuideImporter
{
    /** @return array{guide_channels?:int,programmes?:int,skipped?:string} */
    public function importGuide(Provider $provider, string $version, callable $log): array
    {
        return $this->importUrl($provider, (string) $provider->epg_url, $version, $log);
    }

    /** Download an XMLTV URL and load it into the provider's guide tables (atomic reload). */
    public function importUrl(Provider $provider, string $url, string $version, callable $log): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['skipped' => 'no EPG URL'];
        }

        $dir = storage_path('app/feeds');
        @mkdir($dir, 0777, true);
        $dl = "{$dir}/epg_{$provider->id}_{$version}.dl";

        $log('Downloading EPG guide…');
        $res = SharedDownload::fetch(app(M3uDownloader::class), $url, $dl);
        if (! $res->ok) {
            @unlink($dl);
            $log('EPG download failed: ' . $res->error . ' — keeping channels, skipping guide.');

            return ['skipped' => 'download failed'];
        }
        $log(SharedDownload::describe($res));

        $xmlPath = ProviderStore::xmltvPath($provider->id);
        @unlink($xmlPath);

        // Transparently decompress .xml.gz (static gzipped files curl won't auto-inflate), with a
        // cap on the output: the download was capped as it arrived, but a small gzip can expand
        // into far more than the disk holds.
        if (GuideFile::isGzip($dl)) {
            if ($why = GuideFile::inflate($dl, $xmlPath)) {
                @unlink($dl);
                @unlink($xmlPath);
                $log("EPG file {$why} — keeping channels and the stored guide, skipping this one.");

                return ['skipped' => 'gunzip failed'];
            }
            @unlink($dl);
        } else {
            @rename($dl, $xmlPath);
        }

        // HTML/garbage guard — never feed a login/error page into the parser.
        if (! XmltvParser::looksLikeXml($xmlPath)) {
            @unlink($xmlPath);
            $log('EPG source is not XMLTV (HTML/web page detected) — keeping channels, skipping guide.');

            return ['skipped' => 'not XMLTV'];
        }

        $store   = new ProviderStore($provider->id);
        $minStop = now()->timestamp - 6 * 3600; // keep programmes ending within the last 6h or later

        $store->guideReloadBegin();
        $parsed = XmltvParser::stream(
            $xmlPath,
            fn (array $c) => $store->guideChannel($c['tvg_id'], $c['display_name'], $c['icon']),
            fn (array $p) => $store->guideProgramme($p),
            $minStop,
            self::horizon(),
        );
        $guide = $store->guideReloadCommit();
        @unlink($xmlPath);
        if ($parsed['skipped'] > 0) {
            $log("Skipped {$parsed['skipped']} oversized guide entries (more than ".XmltvParser::MAX_NODES.' XML nodes each).');
        }

        if ($provider->enhance_guide) {
            $enh = $store->enhanceGuideFromChannelNames();
            $guide['enhanced'] = $enh['added'];
            if ($enh['added'] > 0) {
                $guide['programmes'] = $store->guideCounts()['programmes']; // filler removed, events inserted
                $msg = "Guide enhanced: {$enh['added']} event/PPV channels given real guide data from their names";
                if ($enh['cleared'] > 0) {
                    $msg .= "; replaced {$enh['cleared']} \"No EVENT Today\" filler entries";
                }
                $log($msg . '.');
            } elseif ($enh['examined'] > 0) {
                $log("Guide enhance: {$enh['examined']} event channels found, but their events have already ended — kept existing listings.");
            }
        }

        $log("Guide: {$guide['guide_channels']} channels, {$guide['programmes']} programmes (stop ≥ now-6h).");

        return $guide;
    }

    /** Latest programme start kept: guide_max_days ahead. */
    public static function horizon(): int
    {
        return now()->timestamp + max(1, (int) config('guidearr.feed.guide_max_days', 14)) * 86400;
    }
}
