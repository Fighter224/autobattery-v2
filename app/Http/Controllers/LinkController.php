<?php

namespace App\Http\Controllers;

use App\Backup\BackupFailed;
use App\Link\LinkApi;
use App\Support\Systems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** POST /link/{system}/{action}: requests from the other AutoBattery systems. */
class LinkController
{
    public function __invoke(Request $request, string $system, string $action): JsonResponse
    {
        $token = (string) config('autobattery.link_token');
        abort_if($token === '' || ! hash_equals($token, (string) $request->bearerToken()), 401, 'Wrong link token.');
        abort_unless(Systems::runsHere($system), 404, "$system does not run on this computer.");

        try {
            return response()->json(LinkApi::handle($system, $action, $request->all()));
        } catch (InvalidArgumentException|BackupFailed $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
