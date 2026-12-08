@extends('layouts.app')

@section('title_full', __('MCP Connector').' - '.$user->getFullName())

@section('sidebar')
    @include('partials/sidebar_menu_toggle')
    @include('users/sidebar_menu')
@endsection

@section('content')
    <div class="section-heading">{{ __('MCP Connector') }}</div>

    @include('partials/flash_messages')

    <div class="row-container">
        <div class="row">
            <div class="col-md-11 col-lg-9">

                @if (!$enabled)
                    <div class="alert alert-warning">{{ __('The connector is turned off in Manage > Settings > MCP Connector.') }}</div>
                @endif

                @if ($own)
                    <h3>{{ __('Connect an AI assistant') }}</h3>
                    <ol>
                        <li>{{ __('In your AI assistant (Claude, ChatGPT, Cursor or any other app that supports MCP connectors), add a custom connector or MCP server.') }}</li>
                        <li>{{ __('Use this URL:') }} <input type="text" class="form-control input-sized-lg" value="{{ $endpoint }}" readonly onclick="this.select()" style="display:inline-block"></li>
                        <li>{{ __('Choose to sign in, log in to FreeScout, and choose what to allow.') }}</li>
                    </ol>
                    <p class="text-help">{{ __('The assistant sees and changes only what you can see and change in FreeScout. After an update that adds tools, start a new chat so the assistant sees them. Changing your FreeScout password disconnects every app and revokes every personal token.') }}</p>
                @endif

                <h3>{{ __('Connected apps') }}</h3>
                @if (count($apps))
                    <table class="table table-striped">
                        <tr><th>{{ __('App') }}</th><th>{{ __('Can') }}</th><th>{{ __('Connected') }}</th><th>{{ __('Last used') }}</th><th></th></tr>
                        @foreach ($apps as $app)
                            <tr>
                                <td>{{ $app['name'] }} @if ($app['hosts'])<br><small class="text-help">{{ $app['hosts'] }}</small>@endif</td>
                                <td>{{ in_array('send', $app['scopes']) ? __('Read, change and send') : (in_array('write', $app['scopes']) ? __('Read and change') : __('Read')) }}</td>
                                <td>{{ $app['connected'] ? App\User::dateFormat($app['connected']) : '' }}</td>
                                <td>{{ $app['last_used'] ? App\User::dateFormat($app['last_used']) : __('Never') }}</td>
                                <td>
                                    <form method="POST" action="" onsubmit="return confirm('{{ __('Disconnect this app? It will have to sign in again.') }}')">
                                        {{ csrf_field() }}
                                        <input type="hidden" name="action" value="disconnect"><input type="hidden" name="family" value="{{ $app['family'] }}">
                                        <button type="submit" class="btn btn-default btn-xs">{{ __('Disconnect') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </table>
                @else
                    <p class="text-help">{{ __('No apps connected.') }}</p>
                @endif

                <h3>{{ __('Personal tokens') }}</h3>
                <p class="text-help">{{ __('For tools that cannot sign in and use a fixed header instead, such as a command-line assistant. Treat a token like a password.') }}</p>

                @if ($new_token)
                    <div class="alert alert-success">
                        {{ __('Copy your new token now. It will not be shown again.') }}
                        <input type="text" class="form-control" value="{{ $new_token }}" readonly onclick="this.select()">
                    </div>
                @endif

                @if (count($tokens))
                    <table class="table table-striped">
                        <tr><th>{{ __('Name') }}</th><th>{{ __('Can') }}</th><th>{{ __('Created') }}</th><th>{{ __('Last used') }}</th><th>{{ __('Expires') }}</th><th></th></tr>
                        @foreach ($tokens as $token)
                            <tr>
                                <td>{{ $token->name }}</td>
                                <td>{{ $token->hasScope('send') ? __('Read, change and send') : ($token->hasScope('write') ? __('Read and change') : __('Read')) }}</td>
                                <td>{{ App\User::dateFormat($token->created_at) }}</td>
                                <td>{{ $token->last_used_at ? App\User::dateFormat($token->last_used_at) : __('Never') }}</td>
                                <td>{{ $token->expires_at ? App\User::dateFormat($token->expires_at) : __('Never') }}</td>
                                <td>
                                    <form method="POST" action="" onsubmit="return confirm('{{ __('Revoke this token?') }}')">
                                        {{ csrf_field() }}
                                        <input type="hidden" name="action" value="revoke_token"><input type="hidden" name="token_id" value="{{ $token->id }}">
                                        <button type="submit" class="btn btn-default btn-xs">{{ __('Revoke') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </table>
                @endif

                @if ($own)
                    <form method="POST" action="" class="form-inline margin-top">
                        {{ csrf_field() }}
                        <input type="hidden" name="action" value="create_token">
                        <input type="text" name="name" class="form-control" placeholder="{{ __('Name, e.g. assistant on my laptop') }}" maxlength="100" required>
                        <select name="days" class="form-control">
                            <option value="30">{{ __('Expires in 30 days') }}</option>
                            <option value="90" selected>{{ __('Expires in 90 days') }}</option>
                            <option value="365">{{ __('Expires in a year') }}</option>
                            <option value="0">{{ __('Never expires') }}</option>
                        </select>
                        @if ($writes_enabled)
                            <label class="checkbox-inline"><input type="checkbox" name="write" value="1"> {{ __('Allow changes') }}</label>
                        @endif
                        @if ($sending_enabled)
                            <label class="checkbox-inline"><input type="checkbox" name="send" value="1"> {{ __('Allow sending') }}</label>
                        @endif
                        <button type="submit" class="btn btn-primary">{{ __('Create token') }}</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
@endsection
