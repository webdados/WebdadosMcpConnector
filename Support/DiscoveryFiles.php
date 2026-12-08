<?php

namespace Modules\WebdadosMcpConnector\Support;

use Modules\WebdadosMcpConnector\OAuth\OAuthServer;

/**
 * Static copies of the OAuth discovery documents, for installs where FreeScout's own root
 * .htaccess keeps /.well-known away from Laravel.
 *
 * When FreeScout's app root is the web root (common on shared hosting), its root .htaccess
 * rewrites everything into public/ except paths containing /.well-known, so the routes for
 * the discovery documents never run. Apache serves files from the app root's .well-known folder
 * instead, so the documents are written there under names of their own, with a small .htaccess
 * block that serves them at the addresses clients read (only the connector's own paths, never
 * the shared /.well-known/oauth-* ones), as JSON with open CORS. Installs whose web root is
 * public/ do not need any of this; the files are only written when that .htaccess rule is
 * present.
 */
class DiscoveryFiles
{
    const MARKER_BEGIN = '# BEGIN Webdados MCP Connector';
    const MARKER_END = '# END Webdados MCP Connector';

    /**
     * The names the connector wrote up to 0.4, on the shared addresses.
     */
    const OLD_FILES = ['oauth-protected-resource', 'oauth-authorization-server', 'openid-configuration'];

    /**
     * @return array file name => JSON document
     */
    public static function documents()
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

        return [
            'webdados-mcp-connector-resource'     => json_encode(OAuthServer::resourceMetadata(), $flags),
            'webdados-mcp-connector-resource-old' => json_encode(OAuthServer::resourceMetadata(true), $flags),
            'webdados-mcp-connector-server'       => json_encode(OAuthServer::serverMetadata(), $flags),
        ];
    }

    /**
     * Whether FreeScout's root .htaccess hides /.well-known from Laravel.
     */
    public static function needed()
    {
        $htaccess = base_path('.htaccess');

        return is_readable($htaccess) && strpos((string) file_get_contents($htaccess), 'well\-known') !== false;
    }

    /**
     * Writes or refreshes the files when needed. Cheap when they are current: one read per file.
     *
     * @return string[] What was written, for the console command.
     */
    public static function ensure()
    {
        if (!self::needed()) {
            return [];
        }

        $dir = base_path('.well-known');
        if (!is_dir($dir) && !@mkdir($dir, 0755)) {
            return [];
        }

        $written = [];
        foreach (self::documents() as $name => $json) {
            $path = $dir.'/'.$name;
            if (!is_file($path) || file_get_contents($path) !== $json) {
                if (@file_put_contents($path, $json) !== false) {
                    $written[] = $path;
                }
            }
        }

        // The copies on the shared addresses from 0.4 and before, only when they are ours.
        foreach (self::OLD_FILES as $name) {
            $path = $dir.'/'.$name;
            if (is_file($path) && self::isOurs((string) file_get_contents($path)) && @unlink($path)) {
                $written[] = $path.' (removed)';
            }
        }

        $path = OAuthServer::PATH;
        $old = OAuthServer::OLD_PATH;
        $htaccess = $dir.'/.htaccess';
        $block = implode("\n", [
            self::MARKER_BEGIN,
            '<FilesMatch "^webdados-mcp-connector-">',
            '    ForceType application/json',
            '    <IfModule mod_headers.c>',
            '        Header set Access-Control-Allow-Origin "*"',
            '        Header set Cache-Control "no-store"',
            '    </IfModule>',
            '</FilesMatch>',
            '<IfModule mod_rewrite.c>',
            '    RewriteEngine On',
            '    RewriteRule ^oauth-protected-resource/'.$path.'/?$ webdados-mcp-connector-resource [DPI,L]',
            '    RewriteRule ^oauth-protected-resource/'.$old.'/?$ webdados-mcp-connector-resource-old [DPI,L]',
            '    RewriteRule ^(oauth-authorization-server|openid-configuration)/oauth/'.$path.'/?$ webdados-mcp-connector-server [DPI,L]',
            '</IfModule>',
            self::MARKER_END,
        ]);
        $current = is_file($htaccess) ? (string) file_get_contents($htaccess) : '';
        if (strpos($current, $block) === false) {
            // Replace an older version of our block, keep anything else in the file.
            $pattern = '/'.preg_quote(self::MARKER_BEGIN, '/').'.*?'.preg_quote(self::MARKER_END, '/').'\n?/s';
            $other = trim(preg_replace($pattern, '', $current));
            if (@file_put_contents($htaccess, ($other !== '' ? $other."\n\n" : '').$block."\n") !== false) {
                $written[] = $htaccess;
            }
        }

        return $written;
    }

    /**
     * Whether a discovery document was written by this connector, for this install.
     */
    protected static function isOurs($json)
    {
        $doc = json_decode($json, true);
        if (!is_array($doc)) {
            return false;
        }
        $base = OAuthServer::base().'/';
        $connector = [OAuthServer::PATH, OAuthServer::OLD_PATH];
        foreach ($connector as $p) {
            if (($doc['resource'] ?? null) === $base.$p) {
                return true;
            }
            if (strpos((string) ($doc['authorization_endpoint'] ?? ''), $base.'oauth/'.$p.'/') === 0) {
                return true;
            }
        }

        return false;
    }
}
