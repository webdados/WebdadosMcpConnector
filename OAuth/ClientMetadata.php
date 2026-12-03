<?php

namespace Modules\WebdadosMcpConnector\OAuth;

use Modules\WebdadosMcpConnector\Entities\OAuthClient;

/**
 * Client ID Metadata Documents (draft-ietf-oauth-client-id-metadata-document, used by MCP since
 * 2025-11-25): the app's client_id is an https URL serving a JSON document with its name and
 * redirect URIs, so it needs no registration here. The document is fetched when someone signs in,
 * kept in the clients table for its cache lifetime, and fetched again after that.
 */
class ClientMetadata
{
    const MAX_BYTES = 5120;
    const TIMEOUT = 5;
    const MIN_CACHE = 60;
    const MAX_CACHE = 86400;
    const DEFAULT_CACHE = 3600;

    public static function isUrl($client_id)
    {
        return is_string($client_id) && stripos($client_id, 'https://') === 0;
    }

    /**
     * The client for a URL client_id, fetching its document when there is no fresh copy.
     *
     * @return OAuthClient
     *
     * @throws OAuthError With redirect=false: nothing about the app can be trusted yet.
     */
    public static function resolve($url)
    {
        self::checkUrl($url);
        $client = OAuthClient::where('client_id', $url)->first();
        if ($client && $client->metadata_expires_at && $client->metadata_expires_at->isFuture()) {
            return $client;
        }

        list($body, $max_age) = self::fetch($url);
        $document = self::validate($url, $body);

        $client = $client ?: new OAuthClient();
        $client->client_id = $url;
        $client->name = $document['name'];
        $client->redirect_uris = json_encode($document['redirect_uris']);
        $client->auth_method = 'none';
        $client->secret_hash = null;
        $client->metadata_expires_at = now()->addSeconds($max_age);
        $client->save();

        return $client;
    }

    /**
     * An https URL with a path, and nothing that makes two spellings of one URL possible.
     *
     * @throws OAuthError
     */
    public static function checkUrl($url)
    {
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        if (strlen($url) > 191 || !$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || $path === '' || $path === '/' || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('#/\.\.?(/|$)#', $path)
        ) {
            throw new OAuthError('invalid_client', 'The app\'s client_id is not a valid metadata document address.', 400, false);
        }
    }

    /**
     * GET with no redirects, a short timeout and a size cap, only to public addresses (FreeScout's
     * own SSRF checks), with the checked address pinned so DNS cannot change between check and use.
     *
     * @return array [body, cache seconds]
     *
     * @throws OAuthError
     */
    protected static function fetch($url)
    {
        $override = \Eventy::filter('webdadosmcpconnector.client_metadata_fetch', null, $url);
        if (is_array($override)) {
            return [(string) $override[0], self::cacheSeconds($override[1] ?? '')];
        }

        $fail = function ($why) use ($url) {
            return new OAuthError('invalid_client', 'Could not read the app\'s metadata document at '.$url.' ('.$why.').', 400, false);
        };
        $host = parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: 443;
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP)
            || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || !\Helper::checkUrlHost($url) || !\Helper::checkUrlHost('https://'.$ip.'/')
        ) {
            throw $fail('address not allowed');
        }

        $body = '';
        $too_large = false;
        $headers = [];
        $ch = curl_init($url);
        \Helper::setCurlDefaultOptions($ch);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $pair = explode(':', $line, 2);
                if (count($pair) == 2) {
                    $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$too_large) {
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    $too_large = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);
        if (!config('app.proxy')) {
            curl_setopt($ch, CURLOPT_RESOLVE, [$host.':'.$port.':'.$ip]);
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($too_large) {
            throw $fail('larger than '.self::MAX_BYTES.' bytes');
        }
        if ($errno) {
            throw $fail('connection error '.$errno);
        }
        if ($status != 200) {
            throw $fail('HTTP '.$status);
        }

        return [$body, self::cacheSeconds($headers['cache-control'] ?? '')];
    }

    protected static function cacheSeconds($cache_control)
    {
        if (preg_match('/(?:^|,)\s*(no-store|no-cache)\b/i', $cache_control)) {
            return self::MIN_CACHE;
        }
        if (preg_match('/(?:^|,)\s*max-age\s*=\s*"?(\d+)/i', $cache_control, $m)) {
            return max(self::MIN_CACHE, min(self::MAX_CACHE, (int) $m[1]));
        }

        return self::DEFAULT_CACHE;
    }

    /**
     * @return array name, redirect_uris
     *
     * @throws OAuthError
     */
    public static function validate($url, $body)
    {
        $fail = function ($why) {
            return new OAuthError('invalid_client', 'The app\'s metadata document is not valid: '.$why.'.', 400, false);
        };
        $document = json_decode((string) $body, true);
        if (!is_array($document)) {
            throw $fail('not a JSON object');
        }
        if (($document['client_id'] ?? null) !== $url) {
            throw $fail('its client_id is not its own address');
        }
        $method = $document['token_endpoint_auth_method'] ?? 'none';
        $methods = $document['token_endpoint_auth_methods_supported'] ?? null;
        $supports_public = array_key_exists('token_endpoint_auth_methods_supported', $document)
            ? is_array($methods) && in_array('none', $methods, true)
            : $method === 'none';
        if (!$supports_public || isset($document['client_secret']) || isset($document['client_secret_expires_at'])) {
            throw $fail('only public apps are supported ("none" in token_endpoint_auth_methods_supported, or as token_endpoint_auth_method), with no client secret');
        }
        $uris = $document['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            throw $fail('redirect_uris must list between 1 and 10 addresses');
        }
        foreach ($uris as $uri) {
            if (!OAuthServer::isValidRedirectUri($uri)) {
                throw $fail('redirect addresses must be https, or http on a loopback address');
            }
        }
        $name = trim(strip_tags((string) ($document['client_name'] ?? '')));

        return [
            'name'          => mb_substr($name !== '' ? $name : parse_url($url, PHP_URL_HOST), 0, 100),
            'redirect_uris' => array_values($uris),
        ];
    }
}
