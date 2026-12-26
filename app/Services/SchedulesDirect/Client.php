<?php

namespace App\Services\SchedulesDirect;

use App\Support\OutboundUrl;

/**
 * Schedules Direct JSON API (2014-12-01), the calls Guidearr needs and nothing else.
 *
 * - Identifies itself honestly as Guidearr and its version. It never impersonates another client.
 * - Never retries a failed login: Schedules Direct locks an account after repeated bad passwords,
 *   so an auth failure is thrown as SdAuthException and the caller disables the provider.
 * - Every response is size-capped as it arrives (it is decoded in memory), and callers keep batches
 *   small enough that a decoded batch stays far below PHP's memory_limit.
 *
 * The HTTP layer is a callable so tests can replay canned responses without the network:
 * fn(string $method, string $path, ?array $body, ?string $token): array{status:int, body:string}
 */
class Client
{
    public const BASE = 'https://json.schedulesdirect.org/20141201';

    /** Largest response accepted, in bytes. */
    public const MAX_RESPONSE = 48 * 1024 * 1024;

    /** @var callable */
    private $transport;

    private ?string $token = null;

    public function __construct(private string $username, private string $passwordSha1, ?callable $transport = null)
    {
        // Tests bind 'sd.transport' to replay canned responses; production always uses curl.
        $this->transport = $transport ?? (app()->bound('sd.transport') ? app('sd.transport') : self::curlTransport(...));
    }

    public static function userAgent(): string
    {
        return 'Guidearr/'.config('guidearr.version', 'dev').' (+https://github.com/mwlistscom/Guidearr)';
    }

    /** Log in once. Throws SdAuthException on a credentials problem (do not retry), SdException otherwise. */
    public function login(): string
    {
        $r = $this->call('POST', '/token', ['username' => $this->username, 'password' => $this->passwordSha1], false);
        if ((int) ($r['code'] ?? -1) !== 0 || empty($r['token'])) {
            $code = (int) ($r['code'] ?? 0);
            $msg = (string) ($r['message'] ?? 'login failed');
            // 4001 account expired, 4002 locked out, 4003 invalid user, 4004 account disabled, 4005..4009 password/lockout.
            if ($code >= 4001 && $code <= 4009) {
                throw new SdAuthException("Schedules Direct refused the login ({$code}): {$msg}");
            }
            throw new SdException("Schedules Direct login failed ({$code}): {$msg}");
        }

        return $this->token = (string) $r['token'];
    }

    public function status(): array
    {
        return $this->call('GET', '/status');
    }

    public function lineup(string $lineupId): array
    {
        return $this->call('GET', '/lineups/'.rawurlencode($lineupId));
    }

    /** @param list<string> $stationIds @return array<string, array<string, array{md5:string}>> station => date => info */
    public function scheduleMd5(array $stationIds): array
    {
        $r = $this->call('POST', '/schedules/md5', array_map(fn ($s) => ['stationID' => (string) $s], $stationIds));

        return is_array($r) ? $r : [];
    }

    /** @param list<array{stationID:string,date:list<string>}> $req */
    public function schedules(array $req): array
    {
        return $this->call('POST', '/schedules', $req);
    }

    /** @param list<string> $programIds */
    public function programs(array $programIds): array
    {
        return $this->call('POST', '/programs', array_values($programIds));
    }

    private function call(string $method, string $path, ?array $body = null, bool $auth = true): array
    {
        if ($auth && $this->token === null) {
            $this->login();
        }
        $res = ($this->transport)($method, $path, $body, $auth ? $this->token : null);
        $data = json_decode((string) $res['body'], true);
        if (! is_array($data)) {
            throw new SdException("Schedules Direct {$path}: HTTP {$res['status']}, not JSON.");
        }
        // Object-shaped error replies carry a non-zero code (a list response never has one).
        if (isset($data['code']) && (int) $data['code'] !== 0 && ! array_is_list($data)) {
            $code = (int) $data['code'];
            if ($code >= 4001 && $code <= 4009) {
                throw new SdAuthException("Schedules Direct refused the request ({$code}): ".($data['message'] ?? ''));
            }
            throw new SdException("Schedules Direct {$path} error {$code}: ".($data['message'] ?? ''));
        }

        return $data;
    }

    /** @return array{status:int, body:string} */
    private static function curlTransport(string $method, string $path, ?array $body, ?string $token): array
    {
        $url = self::BASE.$path;
        OutboundUrl::assertAllowed($url);
        $buf = '';
        $bytes = 0;
        $ch = curl_init($url);
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: '.self::userAgent()];
        if ($token !== null) {
            $headers[] = 'token: '.$token;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => 'gzip,deflate',
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => 600,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, &$bytes) {
                $bytes += strlen($d);
                if ($bytes > self::MAX_RESPONSE) {
                    return -1;
                }
                $buf .= $d;

                return strlen($d);
            },
        ] + OutboundUrl::curlOptions());
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_exec($ch);
        $err = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($bytes > self::MAX_RESPONSE) {
            throw new SdException("Schedules Direct {$path}: response larger than ".(self::MAX_RESPONSE >> 20).' MB.');
        }
        if ($err) {
            throw new SdException("Schedules Direct {$path}: ".curl_strerror($err));
        }

        return ['status' => $status, 'body' => $buf];
    }
}
