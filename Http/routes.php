<?php

// MCP endpoint, OAuth metadata, registration, token and revocation: no "web" middleware, so no
// session and no CSRF. The bearer token (or the client credentials) is the only credential.
Route::group([
    'prefix'    => \Helper::getSubdirectory(),
    'namespace' => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    Route::post('/mcp-connector', ['uses' => 'McpController@post', 'as' => 'webdadosmcpconnector.mcp']);
    Route::get('/mcp-connector', ['uses' => 'McpController@notAllowed']);
    Route::delete('/mcp-connector', ['uses' => 'McpController@notAllowed']);

    // Protected resource metadata (RFC 9728): the address WWW-Authenticate gives, then the plain
    // and path-suffixed /.well-known forms.
    Route::get('/mcp-connector/oauth-protected-resource', 'OAuthController@resourceMetadata');
    Route::get('/.well-known/oauth-protected-resource', 'OAuthController@resourceMetadata');
    Route::get('/.well-known/oauth-protected-resource/mcp-connector', 'OAuthController@resourceMetadata');
    // Authorization server metadata (RFC 8414) for the issuer /oauth/mcp-connector: the path
    // inserted after /.well-known, as RFC 8414 and OpenID Connect place it, then the OpenID form
    // appended to the issuer, then the plain paths of older clients.
    Route::get('/.well-known/oauth-authorization-server/oauth/mcp-connector', 'OAuthController@serverMetadata');
    Route::get('/.well-known/openid-configuration/oauth/mcp-connector', 'OAuthController@serverMetadata');
    Route::get('/oauth/mcp-connector/.well-known/openid-configuration', 'OAuthController@serverMetadata');
    Route::get('/.well-known/oauth-authorization-server', 'OAuthController@serverMetadata');
    Route::get('/.well-known/openid-configuration', 'OAuthController@serverMetadata');

    Route::post('/oauth/mcp-connector/register', 'OAuthController@register');
    Route::post('/oauth/mcp-connector/token', 'OAuthController@token');
    Route::post('/oauth/mcp-connector/revoke', 'OAuthController@revoke');

    foreach (['/mcp-connector', '/mcp-connector/oauth-protected-resource', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp-connector', '/.well-known/oauth-authorization-server/oauth/mcp-connector', '/.well-known/openid-configuration/oauth/mcp-connector', '/oauth/mcp-connector/.well-known/openid-configuration', '/.well-known/oauth-authorization-server', '/.well-known/openid-configuration', '/oauth/mcp-connector/register', '/oauth/mcp-connector/token', '/oauth/mcp-connector/revoke'] as $path) {
        Route::options($path, 'OAuthController@preflight');
    }
});

// The consent screen runs inside FreeScout's own login.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => \Helper::getSubdirectory(),
    'namespace'  => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    Route::get('/oauth/mcp-connector/authorize', ['uses' => 'OAuthController@authorizeForm', 'as' => 'webdadosmcpconnector.authorize']);
    Route::post('/oauth/mcp-connector/authorize', ['uses' => 'OAuthController@authorizeSubmit']);
});

// "MCP Connector" page in each user's profile.
Route::group([
    'middleware' => ['web', 'auth'],
    'prefix'     => \Helper::getSubdirectory(),
    'namespace'  => 'Modules\WebdadosMcpConnector\Http\Controllers',
], function () {
    Route::get('/users/{id}/mcp-connector', ['uses' => 'ProfileController@show', 'as' => 'webdadosmcpconnector.profile']);
    Route::post('/users/{id}/mcp-connector', ['uses' => 'ProfileController@post']);
});
