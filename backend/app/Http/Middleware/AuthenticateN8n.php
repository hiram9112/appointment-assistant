<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateN8n
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('whatsapp.inbound_token');
        $headers = $request->headers->all('authorization');

        if (! is_string($token) || count($headers) !== 1
            || preg_match('/\ABearer +([A-Za-z0-9._~+\/-]+=*)\z/i', $headers[0], $matches) !== 1
            || ! hash_equals($token, $matches[1])) {
            return response()->json(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        return $next($request);
    }
}
