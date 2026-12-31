<?php

namespace App\Link;

use App\Support\Systems;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Sends a request to another system. If that system runs on this computer the request is handled
 * directly; otherwise it goes over the network to POST {url}/link/{system}/{action}.
 */
final class Link
{
    /** Added to the page port for the port that answers other systems. */
    public const DOOR = 10;

    public static function call(string $to, string $action, array $data = [], ?int $timeout = null): array
    {
        if (in_array($to, config('autobattery.pretend_offline'), true)) {
            throw new LinkUnavailable(Systems::label($to).' is set to look offline (LINK_PRETEND_OFFLINE in .env).');
        }
        if (Systems::runsHere($to)) {
            return Refs::fill(LinkApi::handle($to, $action, $data));
        }

        $base = config("autobattery.urls.$to");
        if (! $base) {
            throw new LinkUnavailable(Systems::label($to).' address is not set (set '.strtoupper($to).'_URL in .env).');
        }

        try {
            $response = Http::connectTimeout(3)->timeout($timeout ?? config('autobattery.link_timeout'))
                ->withToken((string) config('autobattery.link_token'))
                ->acceptJson()
                ->post(self::door($base)."/link/$to/$action", $data);
        } catch (ConnectionException $e) {
            throw new LinkUnavailable(Systems::label($to).' cannot be reached: '.$e->getMessage());
        }

        if ($response->failed()) {
            throw new LinkUnavailable(Systems::label($to).' answered '.$response->status().': '.mb_substr((string) ($response->json('message') ?? 'no reason given'), 0, 300));
        }

        return Refs::fill(LinkApi::smallIds($response->json() ?? []));
    }

    /**
     * Where the other computer answers systems. On Windows PHP serves one request at a time, so two computers whose pages ask each
     * other at the same moment would both wait until they give up. autobattery:serve therefore answers systems on a port of its own
     * (page port + 10). When that port is closed (Docker, or only "artisan serve"), the normal address is used. Looked at once a minute.
     */
    private static function door(string $base): string
    {
        $base = rtrim($base, '/');
        $at = parse_url($base);
        if (! isset($at['host'], $at['port'])) {
            return $base; // a proper web server, many requests at a time
        }

        return Cache::remember("link-door:$base", 60, function () use ($at, $base) {
            $port = $at['port'] + self::DOOR;
            $open = @fsockopen($at['host'], $port, $code, $error, 1);

            return is_resource($open) && fclose($open) ? $at['scheme'].'://'.$at['host'].':'.$port : $base;
        });
    }
}
