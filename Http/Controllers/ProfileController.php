<?php

namespace Modules\WebdadosMcpConnector\Http\Controllers;

use App\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\WebdadosMcpConnector\Auth\Tokens;
use Modules\WebdadosMcpConnector\Entities\RefreshToken;
use Modules\WebdadosMcpConnector\Entities\Token;
use Modules\WebdadosMcpConnector\OAuth\OAuthServer;
use Modules\WebdadosMcpConnector\Support\Settings;
use Modules\WebdadosMcpConnector\Support\SettingsHooks;

/**
 * The "MCP Connector" page in a user's profile: how to connect, connected apps, personal tokens.
 * A user manages their own; an administrator can see and disconnect anyone's, but only the
 * user can create their personal tokens.
 */
class ProfileController extends Controller
{
    /**
     * The page's address up to 0.4.
     */
    public function oldPath($id)
    {
        return redirect()->route('webdadosmcpconnector.profile', ['id' => $id]);
    }

    public function show($id)
    {
        $user = $this->user($id);

        return view('webdadosmcpconnector::profile', [
            'user'           => $user,
            'own'            => auth()->id() == $user->id,
            'endpoint'       => OAuthServer::resource(),
            'enabled'        => Settings::enabled(),
            'writes_enabled' => Settings::writesEnabled(),
            'sending_enabled' => Settings::sendingEnabled(),
            'apps'           => SettingsHooks::connectedApps($user),
            'tokens'         => SettingsHooks::personalTokens($user),
            'new_token'      => session('webdadosmcpconnector_new_token'),
        ]);
    }

    public function post($id, Request $request)
    {
        $user = $this->user($id);
        $own = auth()->id() == $user->id;

        switch ($request->input('action')) {
            case 'create_token':
                if (!$own) {
                    abort(403);
                }
                $name = trim(mb_substr(strip_tags((string) $request->input('name')), 0, 100)) ?: __('Personal token');
                $scopes = [Tokens::SCOPE_READ];
                if (Settings::writesEnabled() && $request->input('write')) {
                    $scopes[] = Tokens::SCOPE_WRITE;
                }
                if (Settings::sendingEnabled() && $request->input('send')) {
                    $scopes[] = Tokens::SCOPE_SEND;
                }
                $days = (int) $request->input('days');
                list(, $plain) = Tokens::create($user->id, Token::TYPE_PERSONAL, $name, $scopes, $days > 0 ? now()->addDays($days) : null);
                // Shown once, on the next page load only.
                $request->session()->flash('webdadosmcpconnector_new_token', $plain);
                $request->session()->flash('flash_success_floating', __('Token created'));
                break;

            case 'revoke_token':
                Token::where('id', (int) $request->input('token_id'))->where('user_id', $user->id)
                    ->where('type', Token::TYPE_PERSONAL)->update(['revoked_at' => now()]);
                $request->session()->flash('flash_success_floating', __('Token revoked'));
                break;

            case 'disconnect':
                $family = (string) $request->input('family');
                if (RefreshToken::where('family', $family)->where('user_id', $user->id)->exists()) {
                    OAuthServer::revokeFamily($family);
                }
                $request->session()->flash('flash_success_floating', __('App disconnected'));
                break;
        }

        // The list of everyone's connections in Manage > Settings posts here too.
        if ($request->input('back') === 'settings' && auth()->user()->isAdmin()) {
            return redirect()->route('settings', ['section' => SettingsHooks::SECTION]);
        }

        return redirect()->route('webdadosmcpconnector.profile', ['id' => $user->id]);
    }

    protected function user($id)
    {
        $user = User::findOrFail($id);
        if (!SettingsHooks::canView(auth()->user(), $user)) {
            abort(403);
        }

        return $user;
    }
}
