<?php

// MCP endpoint, OAuth metadata, registration, token and revocation: no "web" middleware, so no
// session and no CSRF. The bearer token (or the client credentials) is the only credential.
Route::group([
    'prefix'    => \Helper::getSubdirectory(),
    'namespace' => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    $path = \Modules\WebdadosMcpConnector\OAuth\OAuthServer::PATH;
    $old = \Modules\WebdadosMcpConnector\OAuth\OAuthServer::OLD_PATH;
    $preflight = [];

    // The endpoint, at its URL and at the one used up to 0.4, so connections made with the old
    // URL keep working.
    Route::post('/'.$path, ['uses' => 'McpController@post', 'as' => 'webdadosmcpconnector.mcp']);
    foreach ([$path, $old] as $p) {
        if ($p === $old) {
            Route::post('/'.$p, 'McpController@post');
        }
        Route::get('/'.$p, 'McpController@notAllowed');
        Route::delete('/'.$p, 'McpController@notAllowed');
        // Protected resource metadata (RFC 9728): the address WWW-Authenticate gives, and the
        // path-suffixed /.well-known form. Each names the resource it belongs to.
        Route::get('/'.$p.'/oauth-protected-resource', 'OAuthController@resourceMetadata');
        Route::get('/.well-known/oauth-protected-resource/'.$p, 'OAuthController@resourceMetadata');
        // Registration, token and revocation: clients keep calling the addresses they were given.
        Route::post('/oauth/'.$p.'/register', 'OAuthController@register');
        Route::post('/oauth/'.$p.'/token', 'OAuthController@token');
        Route::post('/oauth/'.$p.'/revoke', 'OAuthController@revoke');
        $preflight = array_merge($preflight, ['/'.$p, '/'.$p.'/oauth-protected-resource', '/.well-known/oauth-protected-resource/'.$p, '/oauth/'.$p.'/register', '/oauth/'.$p.'/token', '/oauth/'.$p.'/revoke']);
    }

    // Authorization server metadata (RFC 8414) for the issuer /oauth/webdados-mcp-connector: the
    // path inserted after /.well-known, as RFC 8414 and OpenID Connect place it, then the OpenID
    // form appended to the issuer. Nothing on the shared /.well-known addresses, which belong to
    // no module in particular.
    foreach (['/.well-known/oauth-authorization-server/oauth/'.$path, '/.well-known/openid-configuration/oauth/'.$path, '/oauth/'.$path.'/.well-known/openid-configuration'] as $p) {
        Route::get($p, 'OAuthController@serverMetadata');
        $preflight[] = $p;
    }

    foreach ($preflight as $p) {
        Route::options($p, 'OAuthController@preflight');
    }
});

// The consent screen runs inside FreeScout's own login.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => \Helper::getSubdirectory(),
    'namespace'  => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    $path = \Modules\WebdadosMcpConnector\OAuth\OAuthServer::PATH;
    $old = \Modules\WebdadosMcpConnector\OAuth\OAuthServer::OLD_PATH;
    Route::get('/oauth/'.$path.'/authorize', ['uses' => 'OAuthController@authorizeForm', 'as' => 'webdadosmcpconnector.authorize']);
    Route::post('/oauth/'.$path.'/authorize', ['uses' => 'OAuthController@authorizeSubmit']);
    // A sign-in started before the update, from metadata read then.
    Route::get('/oauth/'.$old.'/authorize', 'OAuthController@authorizeForm');
});

// "MCP Connector" page in each user's profile.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => \Helper::getSubdirectory(),
    'namespace'  => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    $path = \Modules\WebdadosMcpConnector\OAuth\OAuthServer::PATH;
    Route::get('/users/{id}/'.$path, ['uses' => 'ProfileController@show', 'as' => 'webdadosmcpconnector.profile']);
    Route::post('/users/{id}/'.$path, ['uses' => 'ProfileController@post']);
    Route::get('/users/{id}/mcp-connector', ['uses' => 'ProfileController@oldPath']);
});
