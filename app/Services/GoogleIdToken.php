<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies the ID token Google Identity Services hands the browser.
 *
 * The browser is not trusted here. The credential arriving from the client is a
 * JWT signed by Google, and every part of that sentence is checked: the
 * signature against Google's published keys, the audience against our own
 * client id, and the issuer against Google. Skipping the audience check is the
 * classic hole — a valid Google token minted for *someone else's* app would
 * otherwise sign its holder in as any user here.
 *
 * Deliberately not the tokeninfo endpoint: that is a network round trip on
 * every sign-in and Google documents it as a debugging aid. Deliberately not
 * hand-rolled crypto either — signature verification is exactly the thing not
 * to write yourself.
 */
class GoogleIdToken
{
    /** Google publishes its signing keys here and rotates them regularly. */
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * Claims from a verified token, or null if it fails any check.
     *
     * @return array{sub:string,email:string,name:?string}|null
     */
    public function verify(string $credential): ?array
    {
        $clientId = config('services.google.client_id');
        if (blank($clientId)) {
            return null;
        }

        try {
            $payload = (array) JWT::decode($credential, JWK::parseKeySet($this->keys()));
        } catch (Throwable) {
            // Covers a bad signature, an expired token and malformed input
            // alike. The caller turns all of them into one generic failure —
            // telling a client *why* a token was rejected only helps someone
            // probing for a way through.
            return null;
        }

        $audience = (array) ($payload['aud'] ?? []);
        if (! in_array($clientId, $audience, true)) {
            return null;
        }

        if (! in_array($payload['iss'] ?? '', self::ISSUERS, true)) {
            return null;
        }

        // An unverified address must not be trusted: it is the hook an attacker
        // would use to claim an account belonging to that email.
        if (($payload['email_verified'] ?? false) !== true) {
            return null;
        }

        $email = $payload['email'] ?? null;
        $sub = $payload['sub'] ?? null;
        if (blank($email) || blank($sub)) {
            return null;
        }

        return [
            'sub' => (string) $sub,
            'email' => mb_strtolower((string) $email),
            'name' => filled($payload['name'] ?? null) ? (string) $payload['name'] : null,
        ];
    }

    /**
     * Google's signing keys, cached.
     *
     * Cached for hours rather than fetched per sign-in, but well under the
     * rotation period — and a stale key set only means the next request
     * refetches, since decode() fails closed.
     *
     * @return array<string,mixed>
     */
    private function keys(): array
    {
        return Cache::remember('google.jwks', now()->addHours(6), function () {
            $response = Http::timeout(5)->get(self::JWKS_URL);

            return $response->successful() ? $response->json() : [];
        });
    }
}
