<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireExternalAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $digest = filled($token) ? hash('sha256', $token) : null;
        $agent = null;

        foreach ((array) config('external_agent.token_hashes') as $name => $hash) {
            if ($digest !== null && is_string($name) && $name !== '' && is_string($hash) && hash_equals($hash, $digest)) {
                $agent = $name;
            }
        }

        if ($agent === null) {
            return response()->json(['message' => 'Invalid external agent credential.'], 401, [
                'WWW-Authenticate' => 'Bearer',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $request->attributes->set('external_agent_id', $agent);
        $request->headers->set('Accept', 'application/json');
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
