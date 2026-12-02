<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();

        if (! $plainTextToken || ! str_contains($plainTextToken, '|')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        [$tokenId, $secret] = explode('|', $plainTextToken, 2);

        if (! ctype_digit($tokenId) || $secret === '') {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $token = ApiToken::with('user')->find((int) $tokenId);

        if (
            ! $token ||
            ! hash_equals($token->token_hash, hash('sha256', $secret)) ||
            ($token->expires_at !== null && $token->expires_at->isPast())
        ) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $request->setUserResolver(fn () => $token->user);
        $request->attributes->set('apiToken', $token);

        return $next($request);
    }
}
