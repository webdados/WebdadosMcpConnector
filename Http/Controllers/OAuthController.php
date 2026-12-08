<?php

namespace Modules\WebdadosMcpConnector\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\WebdadosMcpConnector\Auth\Tokens;
use Modules\WebdadosMcpConnector\OAuth\OAuthError;
use Modules\WebdadosMcpConnector\OAuth\OAuthServer;
use Modules\WebdadosMcpConnector\Support\Settings;

class OAuthController extends Controller
{
    /**
     * Registrations allowed per IP address per hour.
     */
    const REGISTER_LIMIT = 20;

    const AUTHORIZE_PARAMS = ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'];

    public function resourceMetadata()
    {
        $this->abortIfDisabled();
        OAuthServer::noteRoutedDiscovery();

        return $this->json(OAuthServer::resourceMetadata());
    }

    public function serverMetadata()
    {
        $this->abortIfDisabled();
        OAuthServer::noteRoutedDiscovery();

        return $this->json(OAuthServer::serverMetadata());
    }

    /**
     * CORS preflight for browser-based clients. Nothing here uses cookies, so any origin is fine.
     */
    public function preflight()
    {
        return response('', 204, $this->corsHeaders() + [
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version',
            'Access-Control-Max-Age'       => '86400',
        ]);
    }

    public function register(Request $request)
    {
        $this->abortIfDisabled();

        $key = 'webdadosmcpconnector_register_'.sha1((string) $request->ip());
        \Cache::add($key, 0, 60);
        if (\Cache::increment($key) > self::REGISTER_LIMIT) {
            return $this->json(['error' => 'slow_down', 'error_description' => 'Too many registrations from this address. Try again later.'], 429);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'invalid_client_metadata', 'error_description' => 'The body must be a JSON object.'], 400);
        }

        try {
            return $this->json(OAuthServer::register($data), 201);
        } catch (OAuthError $e) {
            return $this->json($e->toArray(), $e->status);
        }
    }

    /**
     * Consent screen. Runs behind FreeScout's own login (and two-factor authentication, if the
     * module for it is installed).
     */
    public function authorizeForm(Request $request)
    {
        $this->abortIfDisabled();
        $params = $request->only(self::AUTHORIZE_PARAMS);

        try {
            $client = OAuthServer::validateAuthorizationRequest($params);
        } catch (OAuthError $e) {
            return $this->authorizationError($e, $params);
        }

        // FreeScout's Content-Security-Policy has "form-action 'self'", and browsers apply it to
        // the redirect that follows the form too, so going back to the app would be blocked.
        // Allow this app's own redirect origins, on this page only.
        $origins = $client->redirectOrigins();
        \Eventy::addFilter('csp.form_action', function ($value) use ($origins) {
            return trim($value.' '.implode(' ', $origins));
        });

        return view('webdadosmcpconnector::oauth/authorize', [
            'client'    => $client,
            'params'    => $params,
            'offered'   => OAuthServer::offeredScopes(auth()->user()),
            'requested' => OAuthServer::requestedScopes($params['scope'] ?? '', auth()->user()),
            'user'      => auth()->user(),
        ]);
    }

    public function authorizeSubmit(Request $request)
    {
        $this->abortIfDisabled();
        $params = $request->only(self::AUTHORIZE_PARAMS);

        // The form posts the request back; check all of it again rather than trusting it.
        try {
            $client = OAuthServer::validateAuthorizationRequest($params);
        } catch (OAuthError $e) {
            return $this->authorizationError($e, $params);
        }

        if ($request->input('decision') !== 'allow') {
            return $this->authorizationError(new OAuthError('access_denied', 'The user did not allow access.'), $params);
        }

        $scopes = array_intersect((array) $request->input('scopes', []), OAuthServer::offeredScopes(auth()->user()));
        $scopes[] = Tokens::SCOPE_READ;
        $code = OAuthServer::createCode($client, auth()->user(), $params['redirect_uri'], $params['code_challenge'], $scopes);

        return redirect()->away($this->appendQuery($params['redirect_uri'], [
            'code'  => $code,
            'state' => $params['state'] ?? null,
            'iss'   => OAuthServer::issuer(),
        ]));
    }

    public function token(Request $request)
    {
        $this->abortIfDisabled();
        list($user, $password) = $this->basicCredentials($request);

        try {
            $response = OAuthServer::token($request->all(), $user, $password);
        } catch (OAuthError $e) {
            $headers = $e->status == 401 ? ['WWW-Authenticate' => 'Basic realm="FreeScout"'] : [];

            return $this->json($e->toArray(), $e->status, $headers);
        }

        return $this->json($response);
    }

    public function revoke(Request $request)
    {
        $this->abortIfDisabled();
        list($user, $password) = $this->basicCredentials($request);
        OAuthServer::revoke($request->all(), $user, $password);

        return response('', 200, $this->corsHeaders() + ['Cache-Control' => 'no-store']);
    }

    protected function authorizationError(OAuthError $e, array $params)
    {
        if (!$e->redirect) {
            return response()->view('webdadosmcpconnector::oauth/error', ['message' => $e->getMessage()], $e->status);
        }

        return redirect()->away($this->appendQuery($params['redirect_uri'], $e->toArray() + [
            'state' => $params['state'] ?? null,
            'iss'   => OAuthServer::issuer(),
        ]));
    }

    protected function appendQuery($uri, array $query)
    {
        $query = array_filter($query, function ($value) {
            return $value !== null && $value !== '';
        });

        return $uri.(strpos($uri, '?') === false ? '?' : '&').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array [user, password], or [null, null]
     */
    protected function basicCredentials(Request $request)
    {
        $header = (string) $request->headers->get('Authorization');
        if (preg_match('/^Basic\s+(\S+)$/i', $header, $m)) {
            $decoded = base64_decode($m[1], true);
            if ($decoded !== false && strpos($decoded, ':') !== false) {
                list($user, $password) = explode(':', $decoded, 2);

                return [urldecode($user), urldecode($password)];
            }
        }

        return [null, null];
    }

    protected function abortIfDisabled()
    {
        if (!Settings::enabled()) {
            abort(404);
        }
    }

    protected function corsHeaders()
    {
        return ['Access-Control-Allow-Origin' => '*'];
    }

    protected function json($data, $status = 200, array $headers = [])
    {
        return response()->json($data, $status, $headers + $this->corsHeaders() + ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
