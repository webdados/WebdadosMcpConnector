<?php

namespace Modules\WebdadosMcpConnector\Auth;

use Modules\WebdadosMcpConnector\Entities\Token;

/**
 * Creates and verifies access tokens.
 *
 * A token is "wmcp_<selector>_<secret>". The selector finds the row; only a SHA-256 hash of the
 * secret is stored, so a database leak does not leak usable tokens.
 */
class Tokens
{
    const PREFIX = 'wmcp_';

    const SCOPE_READ = 'read';
    const SCOPE_WRITE = 'write';
    const SCOPE_SEND = 'send';

    /**
     * Ends every connection a user has: apps signed in through OAuth, sign-ins not finished yet,
     * and personal tokens. Used when their FreeScout password changes.
     *
     * @return int Tokens and sign-ins ended.
     */
    public static function revokeUser($user_id)
    {
        $now = now();
        $count = \Modules\WebdadosMcpConnector\Entities\RefreshToken::where('user_id', $user_id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
        $count += Token::where('user_id', $user_id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
        \Modules\WebdadosMcpConnector\Entities\OAuthCode::where('user_id', $user_id)->delete();

        return $count;
    }

    /**
     * @return string[]
     */
    public static function allScopes()
    {
        return [self::SCOPE_READ, self::SCOPE_WRITE, self::SCOPE_SEND];
    }

    /**
     * Keeps known scopes only, in a fixed order. Write and send imply read; send implies write.
     *
     * @param string[] $scopes
     *
     * @return string[]
     */
    public static function normalizeScopes(array $scopes)
    {
        $scopes = array_intersect(self::allScopes(), $scopes);
        if (in_array(self::SCOPE_SEND, $scopes, true)) {
            $scopes[] = self::SCOPE_WRITE;
        }
        if ($scopes) {
            $scopes[] = self::SCOPE_READ;
        }

        return array_values(array_intersect(self::allScopes(), array_unique($scopes)));
    }

    /**
     * @return array [Token $token, string $plain_token] The plain token is shown once and never stored.
     */
    public static function create($user_id, $type, $name, array $scopes, $expires_at = null, $client_id = null)
    {
        $selector = bin2hex(random_bytes(8));
        $secret = rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');

        $token = new Token();
        $token->user_id = $user_id;
        $token->type = $type;
        $token->name = $name;
        $token->selector = $selector;
        $token->secret_hash = hash('sha256', $secret);
        $token->scopes = implode(' ', self::normalizeScopes($scopes));
        $token->client_id = $client_id;
        $token->expires_at = $expires_at;
        $token->save();

        return [$token, self::PREFIX.$selector.'_'.$secret];
    }

    /**
     * @return Token|null A usable token, or null.
     */
    public static function find($plain_token)
    {
        if (!is_string($plain_token) || strpos($plain_token, self::PREFIX) !== 0) {
            return null;
        }
        $parts = explode('_', substr($plain_token, strlen(self::PREFIX)), 2);
        if (count($parts) != 2 || !preg_match('/^[0-9a-f]{16}$/', $parts[0])) {
            return null;
        }

        $token = Token::where('selector', $parts[0])->first();
        if (!$token || !hash_equals($token->secret_hash, hash('sha256', $parts[1]))) {
            return null;
        }

        return $token->isUsable() ? $token : null;
    }
}
