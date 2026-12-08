<?php

namespace Modules\WebdadosMcpConnector\OAuth;

use App\User;
use Modules\WebdadosMcpConnector\Auth\Tokens;
use Modules\WebdadosMcpConnector\Entities\OAuthClient;
use Modules\WebdadosMcpConnector\Entities\OAuthCode;
use Modules\WebdadosMcpConnector\Entities\RefreshToken;
use Modules\WebdadosMcpConnector\Entities\Token;
use Modules\WebdadosMcpConnector\Support\Settings;

/**
 * OAuth 2.1 authorization server for the MCP endpoint, as the MCP authorization spec expects:
 * dynamic client registration (RFC 7591), authorization code with PKCE S256 only, resource
 * indicators (RFC 8707), rotating refresh tokens and token revocation (RFC 7009).
 */
class OAuthServer
{
    const ACCESS_TOKEN_TTL = 3600;
    const REFRESH_TOKEN_DAYS = 60;
    const CODE_TTL = 600;

    /**
     * The path everything of the connector lives under, named after the module so no other
     * module picks the same one.
     */
    const PATH = 'webdados-mcp-connector';

    /**
     * The path up to 0.4. The endpoint and the OAuth endpoints keep answering there, so
     * connections made with the old URL go on working; nothing shows it any more.
     */
    const OLD_PATH = 'mcp-connector';

    /**
     * FreeScout's base URL, subfolder included.
     */
    public static function base()
    {
        return rtrim(config('app.url'), '/');
    }

    /**
     * The authorization server's identifier: the connector's own path, where its endpoints live,
     * not FreeScout's bare URL. Its metadata is then read from
     * /.well-known/oauth-authorization-server/oauth/webdados-mcp-connector (RFC 8414, section 3.1), an
     * address of its own, so no other module answering on the plain /.well-known path can take
     * the sign-in over.
     */
    public static function issuer()
    {
        return self::base().'/oauth/'.self::PATH;
    }

    /**
     * The protected resource: the MCP endpoint URL. With $old, the URL used up to 0.4.
     */
    public static function resource($old = false)
    {
        return self::base().'/'.($old ? self::OLD_PATH : self::PATH);
    }

    /**
     * Whether a request came in on one of the old paths (/mcp-connector, its metadata, or
     * /oauth/mcp-connector/...), so the answer can name the resource the client used: clients
     * check that the metadata's resource is the URL they connected to (RFC 9728, section 3.3).
     */
    public static function isOldPath($path)
    {
        return (bool) preg_match('#(^|/)'.preg_quote(self::OLD_PATH, '#').'(/|$)#', (string) $path);
    }

    /**
     * Where clients are told to read the protected resource metadata, in WWW-Authenticate
     * (RFC 9728, section 5.1, allows any URL there). Under the connector's own path:
     * - no other module answers on it, unlike the plain /.well-known path;
     * - it has no ".well-known" in it, so FreeScout's root .htaccess, which keeps any such path
     *   away from the application when the app folder is the web root, routes it like any page.
     * The /.well-known paths keep answering for clients that look there first.
     */
    public static function resourceMetadataUrl($old = false)
    {
        return self::resource($old).'/oauth-protected-resource';
    }

    /**
     * Scopes a client may be granted, given the admin switches.
     *
     * @return string[]
     */
    public static function offeredScopes($user = null)
    {
        $scopes = [Tokens::SCOPE_READ];
        if (Settings::writesEnabled()) {
            $scopes[] = Tokens::SCOPE_WRITE;
        }
        if (Settings::sendingEnabled()) {
            $scopes[] = Tokens::SCOPE_SEND;
        }

        return $scopes;
    }

    public static function resourceMetadata($old = false)
    {
        return [
            'resource'                 => self::resource($old),
            'authorization_servers'    => [self::issuer()],
            'scopes_supported'         => Tokens::allScopes(),
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'FreeScout',
        ];
    }

    public static function serverMetadata()
    {
        $issuer = self::issuer();

        return [
            'issuer'                                => $issuer,
            'authorization_endpoint'                => $issuer.'/authorize',
            'token_endpoint'                        => $issuer.'/token',
            'registration_endpoint'                 => $issuer.'/register',
            'revocation_endpoint'                   => $issuer.'/revoke',
            'scopes_supported'                      => Tokens::allScopes(),
            'response_types_supported'              => ['code'],
            'response_modes_supported'              => ['query'],
            'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'      => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ];
    }

    /**
     * Dynamic client registration.
     *
     * @return array The registration response.
     *
     * @throws OAuthError
     */
    public static function register(array $data)
    {
        $uris = $data['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            throw new OAuthError('invalid_redirect_uri', 'redirect_uris must list between 1 and 10 URIs.');
        }
        foreach ($uris as $uri) {
            if (!self::isValidRedirectUri($uri)) {
                throw new OAuthError('invalid_redirect_uri', 'Redirect URIs must be https, or http on a loopback address, without a fragment.');
            }
        }

        $method = $data['token_endpoint_auth_method'] ?? 'none';
        if (!in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            throw new OAuthError('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.');
        }
        foreach ((array) ($data['grant_types'] ?? ['authorization_code']) as $grant) {
            if (!in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                throw new OAuthError('invalid_client_metadata', 'Unsupported grant type: '.$grant);
            }
        }

        $name = trim(strip_tags((string) ($data['client_name'] ?? '')));
        $name = mb_substr($name !== '' ? $name : 'Unnamed app', 0, 100);

        $client = new OAuthClient();
        $client->client_id = 'wmcpc_'.bin2hex(random_bytes(16));
        $client->name = $name;
        $client->redirect_uris = json_encode(array_values($uris));
        $client->auth_method = $method;
        $secret = null;
        if ($method != 'none') {
            $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $client->secret_hash = hash('sha256', $secret);
        }
        $client->save();

        $response = [
            'client_id'                  => $client->client_id,
            'client_id_issued_at'        => $client->created_at->getTimestamp(),
            'client_name'                => $client->name,
            'redirect_uris'              => $client->getRedirectUris(),
            'token_endpoint_auth_method' => $method,
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
        ];
        if ($secret) {
            $response['client_secret'] = $secret;
            $response['client_secret_expires_at'] = 0;
        }

        return $response;
    }

    public static function isValidRedirectUri($uri)
    {
        if (!is_string($uri) || strlen($uri) > 2000 || strpos($uri, '#') !== false) {
            return false;
        }
        $parts = parse_url($uri);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if ($parts['scheme'] === 'https') {
            return true;
        }

        return $parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true);
    }

    /**
     * Checks an authorization request before the consent screen is shown.
     *
     * @return OAuthClient
     *
     * @throws OAuthError With redirect=false while the redirect URI is not trusted yet.
     */
    public static function validateAuthorizationRequest(array $params)
    {
        $client_id = (string) ($params['client_id'] ?? '');
        // An https client_id is the app's metadata document (CIMD): fetched here, at sign-in.
        $client = ClientMetadata::isUrl($client_id) ? ClientMetadata::resolve($client_id) : OAuthClient::where('client_id', $client_id)->first();
        if (!$client) {
            throw new OAuthError('invalid_client', 'This app is not registered with this FreeScout. Remove the connector from your app and add it again.', 400, false);
        }
        $redirect_uri = (string) ($params['redirect_uri'] ?? '');
        if (!$client->allowsRedirectUri($redirect_uri)) {
            throw new OAuthError('invalid_request', 'The redirect address does not match the one this app registered.', 400, false);
        }

        // From here on, errors go back to the app.
        if (($params['response_type'] ?? '') !== 'code') {
            throw new OAuthError('unsupported_response_type', 'Only response_type=code is supported.');
        }
        if (empty($params['code_challenge']) || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $params['code_challenge'])) {
            throw new OAuthError('invalid_request', 'PKCE is required: send a code_challenge.');
        }
        if (($params['code_challenge_method'] ?? '') !== 'S256') {
            throw new OAuthError('invalid_request', 'Only the S256 code_challenge_method is supported.');
        }
        self::checkResource($params['resource'] ?? null);

        return $client;
    }

    /**
     * RFC 8707: a resource, when given, must be this MCP endpoint, at its URL or at the one used
     * up to 0.4.
     *
     * @throws OAuthError
     */
    public static function checkResource($resource)
    {
        if ($resource === null || $resource === '') {
            return;
        }
        foreach ((array) $resource as $value) {
            if (!in_array(rtrim((string) $value, '/'), [self::resource(), self::resource(true)], true)) {
                throw new OAuthError('invalid_target', 'Unknown resource: '.$value);
            }
        }
    }

    /**
     * Scopes the client asked for, limited to what may be offered. Read is always included.
     *
     * @return string[]
     */
    public static function requestedScopes($scope_param, $user = null)
    {
        $requested = preg_split('/\s+/', (string) $scope_param, -1, PREG_SPLIT_NO_EMPTY);

        return Tokens::normalizeScopes(array_merge([Tokens::SCOPE_READ], array_intersect($requested, self::offeredScopes($user))));
    }

    /**
     * @return string The authorization code, shown once.
     */
    public static function createCode(OAuthClient $client, User $user, $redirect_uri, $code_challenge, array $scopes)
    {
        $code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $row = new OAuthCode();
        $row->code_hash = hash('sha256', $code);
        $row->client_id = $client->client_id;
        $row->user_id = $user->id;
        $row->redirect_uri = $redirect_uri;
        $row->code_challenge = $code_challenge;
        $row->scopes = implode(' ', Tokens::normalizeScopes($scopes));
        $row->expires_at = now()->addSeconds(self::CODE_TTL);
        $row->save();

        // Codes nobody exchanged are only useful to an attacker.
        OAuthCode::where('expires_at', '<', now()->subDay())->delete();

        return $code;
    }

    /**
     * Token endpoint.
     *
     * @return array Token response.
     *
     * @throws OAuthError
     */
    public static function token(array $params, $basic_user = null, $basic_password = null)
    {
        $client = self::authenticateClient($params, $basic_user, $basic_password);
        self::checkResource($params['resource'] ?? null);

        switch ($params['grant_type'] ?? '') {
            case 'authorization_code':
                return self::exchangeCode($client, $params);
            case 'refresh_token':
                return self::refresh($client, $params);
        }

        throw new OAuthError('unsupported_grant_type', 'Use authorization_code or refresh_token.');
    }

    /**
     * @throws OAuthError
     */
    protected static function authenticateClient(array $params, $basic_user, $basic_password)
    {
        $client_id = $basic_user !== null ? $basic_user : (string) ($params['client_id'] ?? '');
        $client = OAuthClient::where('client_id', $client_id)->first();
        if (!$client) {
            throw new OAuthError('invalid_client', 'Unknown client.', 401);
        }
        if ($client->auth_method != 'none') {
            $secret = $basic_user !== null ? (string) $basic_password : (string) ($params['client_secret'] ?? '');
            if (!$client->secret_hash || !hash_equals($client->secret_hash, hash('sha256', $secret))) {
                throw new OAuthError('invalid_client', 'Client authentication failed.', 401);
            }
        }
        $client->last_used_at = now();
        $client->save();

        return $client;
    }

    /**
     * @throws OAuthError
     */
    protected static function exchangeCode(OAuthClient $client, array $params)
    {
        $code = OAuthCode::where('code_hash', hash('sha256', (string) ($params['code'] ?? '')))->first();
        if (!$code) {
            throw new OAuthError('invalid_grant', 'Unknown or already used authorization code.');
        }
        // Single use, whatever happens next.
        $code->delete();

        if ($code->client_id !== $client->client_id || $code->expires_at->isPast()) {
            throw new OAuthError('invalid_grant', 'Authorization code expired or issued to another client.');
        }
        if ((string) ($params['redirect_uri'] ?? '') !== $code->redirect_uri) {
            throw new OAuthError('invalid_grant', 'redirect_uri does not match the authorization request.');
        }
        $verifier = (string) ($params['code_verifier'] ?? '');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) || !hash_equals($code->code_challenge, $challenge)) {
            throw new OAuthError('invalid_grant', 'PKCE verification failed.');
        }

        $user = self::activeUser($code->user_id);

        return self::issueTokens($client, $user, explode(' ', $code->scopes), bin2hex(random_bytes(16)));
    }

    /**
     * Rotating refresh tokens: each one works once. Presenting a used one again means it was
     * copied, so the whole family (every token from that sign-in) is revoked.
     *
     * @throws OAuthError
     */
    protected static function refresh(OAuthClient $client, array $params)
    {
        $row = RefreshToken::where('token_hash', hash('sha256', (string) ($params['refresh_token'] ?? '')))->first();
        if (!$row || $row->client_id !== $client->client_id) {
            throw new OAuthError('invalid_grant', 'Unknown refresh token.');
        }
        if ($row->used_at) {
            self::revokeFamily($row->family);

            throw new OAuthError('invalid_grant', 'Refresh token already used. All tokens from this sign-in were revoked; sign in again.');
        }
        if ($row->revoked_at || ($row->expires_at && $row->expires_at->isPast())) {
            throw new OAuthError('invalid_grant', 'Refresh token expired or revoked. Sign in again.');
        }
        $row->used_at = now();
        $row->save();

        $user = self::activeUser($row->user_id);

        // A refresh may narrow the scopes, never widen them; switches turned off since then apply.
        $scopes = explode(' ', $row->scopes);
        if (!empty($params['scope'])) {
            $scopes = array_intersect($scopes, preg_split('/\s+/', $params['scope'], -1, PREG_SPLIT_NO_EMPTY));
        }
        $scopes = array_intersect($scopes, self::offeredScopes());

        return self::issueTokens($client, $user, $scopes, $row->family);
    }

    /**
     * @throws OAuthError
     */
    protected static function activeUser($user_id)
    {
        $user = User::find($user_id);
        if (!$user || $user->status != User::STATUS_ACTIVE) {
            throw new OAuthError('invalid_grant', 'This FreeScout user is no longer active.');
        }

        return $user;
    }

    protected static function issueTokens(OAuthClient $client, User $user, array $scopes, $family)
    {
        $scopes = Tokens::normalizeScopes(array_merge([Tokens::SCOPE_READ], $scopes));

        list($token, $plain_access) = Tokens::create($user->id, Token::TYPE_OAUTH, $client->name, $scopes, now()->addSeconds(self::ACCESS_TOKEN_TTL), $client->client_id);
        $token->family = $family;
        $token->save();

        $plain_refresh = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $refresh = new RefreshToken();
        $refresh->token_hash = hash('sha256', $plain_refresh);
        $refresh->family = $family;
        $refresh->client_id = $client->client_id;
        $refresh->user_id = $user->id;
        $refresh->scopes = implode(' ', $scopes);
        $refresh->expires_at = now()->addDays(self::REFRESH_TOKEN_DAYS);
        $refresh->save();

        // Expired access tokens and old refresh tokens are dead weight.
        Token::where('type', Token::TYPE_OAUTH)->where('expires_at', '<', now()->subDay())->delete();
        RefreshToken::where('expires_at', '<', now())->delete();

        return [
            'access_token'  => $plain_access,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TOKEN_TTL,
            'refresh_token' => $plain_refresh,
            'scope'         => implode(' ', $scopes),
        ];
    }

    public static function revokeFamily($family)
    {
        RefreshToken::where('family', $family)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Token::where('family', $family)->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    /**
     * RFC 7009: always succeeds from the client's point of view.
     */
    public static function revoke(array $params, $basic_user = null, $basic_password = null)
    {
        try {
            $client = self::authenticateClient($params, $basic_user, $basic_password);
        } catch (OAuthError $e) {
            return;
        }
        $value = (string) ($params['token'] ?? '');

        $refresh = RefreshToken::where('token_hash', hash('sha256', $value))->where('client_id', $client->client_id)->first();
        if ($refresh) {
            self::revokeFamily($refresh->family);

            return;
        }
        $token = Tokens::find($value);
        if ($token && $token->client_id === $client->client_id && $token->family) {
            self::revokeFamily($token->family);
        }
    }
}
