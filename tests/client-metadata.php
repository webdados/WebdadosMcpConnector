<?php

require __DIR__.'/../OAuth/OAuthError.php';
require __DIR__.'/../OAuth/OAuthServer.php';
require __DIR__.'/../OAuth/ClientMetadata.php';

use Modules\WebdadosMcpConnector\OAuth\ClientMetadata;
use Modules\WebdadosMcpConnector\OAuth\OAuthError;

$url = 'https://example.com/client.json';
$base = ['client_id' => $url, 'redirect_uris' => ['https://example.com/callback']];
$cases = [
    'legacy default' => [[], true],
    'legacy public' => [['token_endpoint_auth_method' => 'none'], true],
    'legacy confidential' => [['token_endpoint_auth_method' => 'private_key_jwt'], false],
    'ChatGPT metadata' => [['token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt']], true],
    'no public method' => [['token_endpoint_auth_methods_supported' => ['private_key_jwt']], false],
    'empty methods' => [['token_endpoint_auth_methods_supported' => []], false],
    'invalid methods' => [['token_endpoint_auth_methods_supported' => 'none'], false],
    'null methods' => [['token_endpoint_auth_methods_supported' => null], false],
    'secret with public method' => [['token_endpoint_auth_methods_supported' => ['none'], 'client_secret' => 'secret'], false],
    'secret expiry with public method' => [['token_endpoint_auth_methods_supported' => ['none'], 'client_secret_expires_at' => 0], false],
];

foreach ($cases as $name => $case) {
    try {
        ClientMetadata::validate($url, json_encode(array_merge($base, $case[0])));
        $accepted = true;
    } catch (OAuthError $e) {
        $accepted = false;
    }
    if ($accepted !== $case[1]) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    echo "ok: $name\n";
}
