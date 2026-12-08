<?php

namespace Modules\WebdadosMcpConnector\Http\Controllers;

use App\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\WebdadosMcpConnector\Auth\Tokens;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\Server;
use Modules\WebdadosMcpConnector\OAuth\OAuthServer;
use Modules\WebdadosMcpConnector\Support\Settings;

/**
 * Streamable HTTP transport, stateless: each POST carries one JSON-RPC message (or a batch, from
 * clients on the 2025-03-26 revision) and gets a plain JSON answer. No SSE stream, no sessions.
 */
class McpController extends Controller
{
    public function post(Request $request)
    {
        if (!Settings::enabled()) {
            abort(404);
        }

        $origin = $request->headers->get('Origin');
        if ($origin && !in_array(Settings::origin($origin), Settings::allowedOrigins(), true)) {
            return $this->json(Server::error(null, Server::INVALID_REQUEST, 'Origin not allowed'), 403);
        }

        $context = $this->authenticate($request);
        if (!$context) {
            // A client without a token is about to look for the OAuth metadata: make sure it can.
            \Modules\WebdadosMcpConnector\Support\DiscoveryFiles::ensure();

            // Points clients to the OAuth metadata, so they can sign the user in on their own.
            return $this->json(Server::error(null, Server::INVALID_REQUEST, 'Unauthorized'), 401, [
                'WWW-Authenticate' => 'Bearer realm="FreeScout", resource_metadata="'.OAuthServer::resourceMetadataUrl(OAuthServer::isOldPath($request->path())).'", scope="read"',
            ]);
        }

        $message = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->json(Server::error(null, Server::PARSE_ERROR, 'Parse error'), 400);
        }

        // Core code that reads auth()->user() sees the connected user.
        auth()->setUser($context->user);

        $server = new Server($context);
        $is_batch = is_array($message) && $message && array_keys($message) === range(0, count($message) - 1);
        if ($is_batch) {
            $responses = array_values(array_filter(array_map([$server, 'handle'], $message)));

            return $responses ? $this->json($responses) : response('', 202);
        }

        $response = $server->handle($message);

        return $response === null ? response('', 202) : $this->json($response);
    }

    /**
     * GET would open a server-to-client SSE stream and DELETE would end a session; this server has neither.
     */
    public function notAllowed()
    {
        return response('', 405, ['Allow' => 'POST']);
    }

    /**
     * @return Context|null
     */
    protected function authenticate(Request $request)
    {
        $header = (string) $request->headers->get('Authorization');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return null;
        }
        $token = Tokens::find($m[1]);
        if (!$token) {
            return null;
        }
        $user = User::find($token->user_id);
        if (!$user || $user->status != User::STATUS_ACTIVE) {
            return null;
        }

        // Record use at most once a minute, so busy clients do not write on every call.
        if (!$token->last_used_at || $token->last_used_at->diffInSeconds() > 60) {
            $token->last_used_at = now();
            $token->save();
        }

        return new Context($user, $token);
    }

    protected function json($data, $status = 200, array $headers = [])
    {
        return response()->json($data, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
