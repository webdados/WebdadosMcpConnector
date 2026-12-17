<?php

namespace Modules\WebdadosMcpConnector\Support;

use Modules\WebdadosMcpConnector\Entities\RefreshToken;
use Modules\WebdadosMcpConnector\Entities\Token;
use Modules\WebdadosMcpConnector\OAuth\OAuthServer;

/**
 * The module's section in Manage > Settings, and the "MCP Connector" page in each user's profile
 * menu.
 */
class SettingsHooks
{
    const SECTION = 'webdadosmcpconnector';

    public static function register()
    {
        // The sparkle icon used by the settings section and the profile menu (Public/css/module.css).
        \Eventy::addFilter('stylesheets', function ($styles) {
            $styles[] = \Module::getPublicPath('webdadosmcpconnector').'/css/module.css';

            return $styles;
        });

        \Eventy::addFilter('settings.sections', function ($sections) {
            $sections[self::SECTION] = ['title' => __('MCP Connector'), 'icon' => 'wmcp-sparkle', 'order' => 560];

            return $sections;
        }, 30);

        \Eventy::addFilter('settings.section_params', function ($params, $section) {
            if ($section != self::SECTION) {
                return $params;
            }
            $params['settings'] = [
                // A checkbox left unticked is not posted: the default tells core what that means.
                Settings::OPTION_PREFIX.'enabled'         => ['default' => true],
                Settings::OPTION_PREFIX.'writes_enabled'  => ['default' => false],
                Settings::OPTION_PREFIX.'sending_enabled' => ['default' => false],
                Settings::OPTION_PREFIX.'allowed_origins' => [],
            ];
            // Only shown with the WooCommerce module active.
            if (\Modules\WebdadosMcpConnector\Integrations\WooCommerce::active()) {
                $params['settings'][Settings::OPTION_PREFIX.'order_addresses'] = ['default' => false];
            }

            return $params;
        }, 20, 2);

        \Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            if ($section != self::SECTION) {
                return $settings;
            }
            foreach (['enabled', 'writes_enabled', 'sending_enabled', 'allowed_origins'] as $key) {
                $settings[Settings::OPTION_PREFIX.$key] = Settings::get($key);
            }
            // The list FreeScout saves from: without the WooCommerce module the switch is not on
            // the page, so it is left out and its stored value is kept.
            if (\Modules\WebdadosMcpConnector\Integrations\WooCommerce::active()) {
                $settings[Settings::OPTION_PREFIX.'order_addresses'] = Settings::get('order_addresses');
            }

            return $settings;
        }, 20, 2);

        \Eventy::addFilter('settings.view', function ($view, $section) {
            return $section == self::SECTION ? 'webdadosmcpconnector::settings' : $view;
        }, 20, 2);

        \Eventy::addAction('user.profile.menu.after_profile', function ($user) {
            if (self::canView(auth()->user(), $user)) {
                $active = \Route::currentRouteName() == 'webdadosmcpconnector.profile' ? ' class="active"' : '';
                echo '<li'.$active.'><a href="'.route('webdadosmcpconnector.profile', ['id' => $user->id]).'"><i class="glyphicon glyphicon-wmcp-sparkle"></i> '.e(__('MCP Connector')).'</a></li>';
            }
        });
    }

    /**
     * A user manages their own connections; an administrator can see and disconnect anyone's.
     */
    public static function canView($viewer, $user)
    {
        return $viewer && $user && ($viewer->id == $user->id || $viewer->isAdmin());
    }

    /**
     * Data for the settings section beyond the stored options.
     */
    public static function overview()
    {
        $discovery = DiscoveryFiles::needed();

        return [
            'endpoint'          => OAuthServer::resource(),
            'discovery_static'  => $discovery,
            'discovery_ok'      => !$discovery || is_file(base_path('.well-known/webdados-mcp-connector-server')),
            'connected_users'   => RefreshToken::whereNull('revoked_at')->whereNull('used_at')->where('expires_at', '>', now())->distinct()->count('user_id'),
            'personal_tokens'   => self::personalTokens()->count(),
        ];
    }

    /**
     * Apps connected through OAuth, one entry per sign-in, still able to refresh: one user's, or
     * everyone's (for administrators) when no user is given.
     *
     * @return array
     */
    public static function connectedApps($user = null)
    {
        $apps = [];
        $query = RefreshToken::whereNull('revoked_at')->whereNull('used_at')->where('expires_at', '>', now());
        if ($user) {
            $query->where('user_id', $user->id);
        }
        $live = $query->orderBy('id', 'desc')->get();
        foreach ($live as $refresh) {
            if (isset($apps[$refresh->family])) {
                continue;
            }
            $client = \Modules\WebdadosMcpConnector\Entities\OAuthClient::where('client_id', $refresh->client_id)->first();
            $first = RefreshToken::where('family', $refresh->family)->min('created_at');
            // Access tokens are deleted a day after they expire, and their last use with them: the
            // latest renewal of the sign-in (a refresh, or the sign-in itself) also counts as use.
            $last = max((string) Token::where('family', $refresh->family)->max('last_used_at'), (string) RefreshToken::where('family', $refresh->family)->max('created_at')) ?: null;
            $apps[$refresh->family] = [
                'user_id'    => (int) $refresh->user_id,
                'family'     => $refresh->family,
                'name'       => $client ? $client->name : __('Unknown app'),
                'hosts'      => $client ? implode(', ', $client->redirectHosts()) : '',
                'scopes'     => explode(' ', $refresh->scopes),
                'connected'  => $first,
                'last_used'  => $last,
            ];
        }

        return array_values($apps);
    }

    /**
     * Personal tokens still valid: one user's, or everyone's when no user is given.
     *
     * @return \Illuminate\Support\Collection
     */
    public static function personalTokens($user = null)
    {
        $query = Token::where('type', Token::TYPE_PERSONAL)->whereNull('revoked_at')
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            });
        if ($user) {
            $query->where('user_id', $user->id);
        }

        return $query->orderBy('id', 'desc')->get();
    }

    /**
     * Every connection, for the settings page: apps and personal tokens, with their user.
     *
     * @return array
     */
    public static function allConnections()
    {
        $rows = [];
        foreach (self::connectedApps() as $app) {
            $rows[] = ['user_id' => $app['user_id'], 'kind' => 'app', 'name' => $app['name'], 'detail' => $app['hosts'],
                'scopes' => $app['scopes'], 'since' => $app['connected'], 'last_used' => $app['last_used'], 'family' => $app['family']];
        }
        foreach (self::personalTokens() as $token) {
            $rows[] = ['user_id' => (int) $token->user_id, 'kind' => 'token', 'name' => $token->name, 'detail' => '',
                'scopes' => array_values(array_filter(['read', $token->hasScope('write') ? 'write' : null, $token->hasScope('send') ? 'send' : null])),
                'since' => $token->created_at, 'last_used' => $token->last_used_at, 'token_id' => $token->id];
        }
        $users = \App\User::whereIn('id', array_unique(array_column($rows, 'user_id')))->get()->keyBy('id');
        foreach ($rows as $i => $row) {
            $rows[$i]['user'] = $users->get($row['user_id']);
        }
        usort($rows, function ($a, $b) {
            return strcmp((string) $b['last_used'], (string) $a['last_used']);
        });

        return $rows;
    }
}
