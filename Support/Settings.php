<?php

namespace Modules\WebdadosMcpConnector\Support;

/**
 * Admin switches, stored in FreeScout's options table.
 */
class Settings
{
    const OPTION_PREFIX = 'webdadosmcpconnector.';

    /**
     * Defaults: the endpoint is on once the module is active; changes stay off until an
     * administrator turns them on. Sending is on, but only counts once changes are on, so
     * installs that allowed changes and sending with the single switch of 0.5 and earlier keep
     * sending.
     */
    const DEFAULTS = [
        'enabled'         => true,
        'writes_enabled'  => false,
        'sending_enabled' => true,
        'allowed_origins' => "https://claude.ai\nhttps://claude.com",
        // Customers' addresses and phone numbers in get_customer_orders: personal data, off
        // until an administrator turns it on.
        'order_addresses' => false,
    ];

    public static function get($key)
    {
        return \Option::get(self::OPTION_PREFIX.$key, self::DEFAULTS[$key] ?? null);
    }

    public static function set($key, $value)
    {
        \Option::set(self::OPTION_PREFIX.$key, $value);
    }

    public static function enabled()
    {
        return (bool) self::get('enabled');
    }

    public static function writesEnabled()
    {
        return (bool) self::get('writes_enabled');
    }

    /**
     * Sending needs its own switch and the one for changes: each person still chooses, when
     * connecting, whether their assistant may send, and every email needs confirm_send.
     */
    public static function sendingEnabled()
    {
        return self::writesEnabled() && (bool) self::get('sending_enabled');
    }

    /**
     * What a connection can do now: the scopes it was granted, limited to what the switches allow.
     *
     * @param string[] $scopes
     */
    public static function accessLabel(array $scopes)
    {
        if (in_array('send', $scopes, true) && self::sendingEnabled()) {
            return __('Read, change and send');
        }
        if (in_array('write', $scopes, true) && self::writesEnabled()) {
            return __('Read and change');
        }

        return __('Read');
    }

    /**
     * Whether get_customer_orders includes each order's billing and shipping details.
     */
    public static function orderAddressesEnabled()
    {
        return (bool) self::get('order_addresses');
    }

    /**
     * Browser origins allowed to call the endpoint, besides FreeScout's own. Requests without an
     * Origin header (desktop and server-side clients) are not affected.
     *
     * @return string[]
     */
    public static function allowedOrigins()
    {
        $origins = preg_split('/[\s,]+/', (string) self::get('allowed_origins'), -1, PREG_SPLIT_NO_EMPTY);
        $origins[] = self::origin(config('app.url'));

        return array_values(array_unique(array_filter(array_map([self::class, 'origin'], $origins))));
    }

    /**
     * scheme://host[:port] of a URL, lowercase.
     */
    public static function origin($url)
    {
        $parts = parse_url(trim((string) $url));
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        return strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }
}
