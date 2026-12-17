<?php

namespace App\Link;

use App\Support\Systems;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Sends a request to another system. If that system runs on this computer the request is handled
 * directly; otherwise it goes over the network to POST {url}/link/{system}/{action}.
 */
final class Link
{
    public static function call(string $to, string $action, array $data = [], ?int $timeout = null): array
    {
        if (in_array($to, config('autobattery.pretend_offline'), true)) {
            throw new LinkUnavailable(Systems::label($to).' is set to look offline (LINK_PRETEND_OFFLINE in .env).');
        }
        if (Systems::runsHere($to)) {
            return LinkApi::handle($to, $action, $data);
        }

        $base = config("autobattery.urls.$to");
        if (! $base) {
            throw new LinkUnavailable(Systems::label($to).' address is not set (set '.strtoupper($to).'_URL in .env).');
        }

        try {
            $response = Http::connectTimeout(3)->timeout($timeout ?? config('autobattery.link_timeout'))
                ->withToken((string) config('autobattery.link_token'))
                ->acceptJson()
                ->post(rtrim($base, '/')."/link/$to/$action", $data);
        } catch (ConnectionException $e) {
            throw new LinkUnavailable(Systems::label($to).' cannot be reached: '.$e->getMessage());
        }

        if ($response->failed()) {
            throw new LinkUnavailable(Systems::label($to).' answered '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        return LinkApi::smallIds($response->json() ?? []); // also when the other system runs an older version
    }
}
