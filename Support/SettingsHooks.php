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
            foreach (['enabled', 'writes_enabled', 'allowed_origins'] as $key) {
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
            'discovery_ok'      => !$discovery || is_file(base_path('.well-known/oauth-authorization-server')),
            'connected_users'   => RefreshToken::whereNull('revoked_at')->whereNull('used_at')->where('expires_at', '>', now())->distinct()->count('user_id'),
            'personal_tokens'   => Token::where('type', Token::TYPE_PERSONAL)->whereNull('revoked_at')->count(),
        ];
    }

    /**
     * Apps a user connected through OAuth, one entry per sign-in, still able to refresh.
     *
     * @return array
     */
    public static function connectedApps($user)
    {
        $apps = [];
        $live = RefreshToken::where('user_id', $user->id)->whereNull('revoked_at')->whereNull('used_at')
            ->where('expires_at', '>', now())->orderBy('id', 'desc')->get();
        foreach ($live as $refresh) {
            if (isset($apps[$refresh->family])) {
                continue;
            }
            $client = \Modules\WebdadosMcpConnector\Entities\OAuthClient::where('client_id', $refresh->client_id)->first();
            $first = RefreshToken::where('family', $refresh->family)->min('created_at');
            $last = Token::where('family', $refresh->family)->max('last_used_at');
            $apps[$refresh->family] = [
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
}
