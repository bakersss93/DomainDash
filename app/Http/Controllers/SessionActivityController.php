<?php

namespace App\Http\Controllers;

use App\Services\Auth\SessionPolicy;
use Illuminate\Http\Request;

/**
 * Backs the "You'll be signed out soon" warning. `status` is a background route (it never counts as activity, see
 * SessionPolicy::BACKGROUND_ROUTES); `keepAlive` is only ever called when the person clicks "Stay signed in".
 */
class SessionActivityController extends Controller
{
    public function status(Request $request)
    {
        return $this->respond($request);
    }

    public function keepAlive(Request $request)
    {
        // Explicit click: counts as activity immediately (the middleware's one-minute write throttle is skipped).
        $request->session()->put(SessionPolicy::LAST_ACTIVITY_AT, now()->getTimestamp());

        return $this->respond($request);
    }

    private function respond(Request $request)
    {
        $limits = $request->attributes->get('session_limits');
        $state = $limits ? SessionPolicy::remaining($request->session(), $limits) : ['remaining' => null, 'reason' => 'idle'];

        return response()->json($state + ['warn_seconds' => SessionPolicy::WARN_SECONDS])->header('Cache-Control', 'no-store');
    }
}
