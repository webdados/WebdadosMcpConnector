@php
    $prefix = \Modules\WebdadosMcpConnector\Support\Settings::OPTION_PREFIX;
    $overview = \Modules\WebdadosMcpConnector\Support\SettingsHooks::overview();
@endphp
<form class="form-horizontal margin-top margin-bottom" method="POST" action="">
    {{ csrf_field() }}

    <div class="form-group">
        <label class="col-sm-2 control-label">{{ __('Connector URL') }}</label>
        <div class="col-sm-6">
            <input type="text" class="form-control input-sized-lg" value="{{ $overview['endpoint'] }}" readonly onclick="this.select()">
            <p class="form-help">
                {{ __('Each person adds this URL as a custom connector in their AI assistant (Claude, ChatGPT, Cursor or any other app that supports MCP connectors) and signs in with their own FreeScout login. The assistant then sees and changes only what that person can in FreeScout.') }}
                {{ __('Connected people: :users. Personal tokens in use: :tokens.', ['users' => $overview['connected_users'], 'tokens' => $overview['personal_tokens']]) }}
            </p>
            @if ($overview['discovery_static'])
                <p class="form-help">
                    @if ($overview['discovery_ok'])
                        {{ __('The sign-in settings are served from the .well-known folder, because FreeScout\'s .htaccess keeps that folder away from the application.') }}
                    @else
                        <span class="text-danger">{{ __('The sign-in settings could not be written to the .well-known folder. Check that the web server user can write to it.') }}</span>
                    @endif
                </p>
            @endif
        </div>
    </div>

    <div class="form-group">
        <label for="mcp_enabled" class="col-sm-2 control-label">{{ __('Enabled') }}</label>
        <div class="col-sm-6">
            <div class="controls">
                <div class="onoffswitch-wrap">
                    <div class="onoffswitch">
                        <input type="checkbox" name="settings[{{ $prefix }}enabled]" value="1" id="mcp_enabled" class="onoffswitch-checkbox" @if ($settings[$prefix.'enabled']) checked @endif>
                        <label class="onoffswitch-label" for="mcp_enabled"></label>
                    </div>
                </div>
            </div>
            <p class="form-help">{{ __('When off, the connector answers nothing and nobody can connect.') }}</p>
        </div>
    </div>

    <div class="form-group mcp-needs-enabled" @if (!$settings[$prefix.'enabled']) style="display:none" @endif>
        <label for="mcp_writes" class="col-sm-2 control-label">{{ __('Allow changes') }}</label>
        <div class="col-sm-6">
            <div class="controls">
                <div class="onoffswitch-wrap">
                    <div class="onoffswitch">
                        <input type="checkbox" name="settings[{{ $prefix }}writes_enabled]" value="1" id="mcp_writes" class="onoffswitch-checkbox" @if ($settings[$prefix.'writes_enabled']) checked @endif>
                        <label class="onoffswitch-label" for="mcp_writes"></label>
                    </div>
                </div>
            </div>
            <p class="form-help">{{ __('Lets assistants add notes, save reply drafts and new conversation drafts, change the status and assignee of conversations, move conversations to another mailbox, merge conversations (a merge cannot be undone), and delete conversations (they can be restored from the Deleted folder). When connecting, each person chooses whether their assistant may make changes. Every change is recorded.') }}</p>
        </div>
    </div>

    <div class="form-group mcp-needs-enabled" id="mcp_sending_group" @if (!$settings[$prefix.'enabled'] || !$settings[$prefix.'writes_enabled']) style="display:none" @endif>
        <label for="mcp_sending" class="col-sm-2 control-label">{{ __('Allow sending') }}</label>
        <div class="col-sm-6">
            <div class="controls">
                <div class="onoffswitch-wrap">
                    <div class="onoffswitch">
                        <input type="checkbox" name="settings[{{ $prefix }}sending_enabled]" value="1" id="mcp_sending" class="onoffswitch-checkbox" @if ($settings[$prefix.'sending_enabled']) checked @endif>
                        <label class="onoffswitch-label" for="mcp_sending"></label>
                    </div>
                </div>
            </div>
            <p class="form-help">{{ __('Lets assistants send replies and new emails to customers. When connecting, each person chooses whether their assistant may send. Each email is sent only when the person tells the assistant to send it. Turn this off for "the assistant drafts, a person reviews and sends in FreeScout": apps already connected lose the ability to send at once, and apps that have to refresh their access are not offered it again. After turning it back on, those apps have to be connected again to send. Replies an assistant already scheduled with Send Later are still sent at their time: cancel them in FreeScout if they should not go out.') }}</p>
        </div>
    </div>

    @if (\Modules\WebdadosMcpConnector\Integrations\WooCommerce::active())
    <div class="form-group mcp-needs-enabled" @if (!$settings[$prefix.'enabled']) style="display:none" @endif>
        <label for="mcp_order_addresses" class="col-sm-2 control-label">{{ __('Customer addresses in orders') }}</label>
        <div class="col-sm-6">
            <div class="controls">
                <div class="onoffswitch-wrap">
                    <div class="onoffswitch">
                        <input type="checkbox" name="settings[{{ $prefix }}order_addresses]" value="1" id="mcp_order_addresses" class="onoffswitch-checkbox" @if ($settings[$prefix.'order_addresses']) checked @endif>
                        <label class="onoffswitch-label" for="mcp_order_addresses"></label>
                    </div>
                </div>
            </div>
            <p class="form-help">{{ __('Adds the billing and shipping details of each order (name, company, address, postcode, city, country, phone and email) to the orders assistants read.') }}</p>
            <p class="form-help text-warning">{{ __('Turning this on sends your customers\' personal data (PII) to the AI assistant of every person who connects to this MCP connector.') }}</p>
        </div>
    </div>
    @endif

    <div class="form-group mcp-needs-enabled" @if (!$settings[$prefix.'enabled']) style="display:none" @endif>
        <label for="mcp_origins" class="col-sm-2 control-label">{{ __('Allowed web apps') }}</label>
        <div class="col-sm-6">
            <textarea id="mcp_origins" name="settings[{{ $prefix }}allowed_origins]" class="form-control input-sized-lg" rows="3">{{ $settings[$prefix.'allowed_origins'] }}</textarea>
            <p class="form-help">{{ __('Web addresses allowed to call the connector from a browser, one per line. Desktop apps, and assistants that connect from their own servers, do not need to be listed.') }}</p>
        </div>
    </div>

    <div class="form-group margin-top">
        <div class="col-sm-6 col-sm-offset-2">
            <button type="submit" class="btn btn-primary">{{ __('Save') }}</button>
        </div>
    </div>
</form>
<script type="text/javascript" {!! method_exists('\Helper', 'cspNonceAttr') ? \Helper::cspNonceAttr() : '' !!}>
    // The settings below are shown only while the connector is enabled, and sending only while
    // changes are allowed too. Hidden rows stay in the form, so their values are kept.
    (function () {
        var enabled = document.getElementById('mcp_enabled'), writes = document.getElementById('mcp_writes');
        function update() {
            document.querySelectorAll('.mcp-needs-enabled').forEach(function (row) {
                row.style.display = enabled.checked && (row.id !== 'mcp_sending_group' || writes.checked) ? '' : 'none';
            });
        }
        enabled.addEventListener('change', update);
        writes.addEventListener('change', update);
    })();
</script>

@php
    $connections = \Modules\WebdadosMcpConnector\Support\SettingsHooks::allConnections();
@endphp
<h3 class="margin-top">{{ __('Connections') }}</h3>
<p class="text-help">{{ __('Every app signed in and every personal token in use, for all users. Disconnecting an app or revoking a token ends its access at once; the person can connect again with their own login.') }}</p>
@if (count($connections))
    <table class="table table-striped">
        <tr><th>{{ __('User') }}</th><th>{{ __('App or token') }}</th><th>{{ __('Can') }}</th><th>{{ __('Since') }}</th><th>{{ __('Last used') }}</th><th></th></tr>
        @foreach ($connections as $connection)
            <tr>
                <td>
                    @if ($connection['user'])
                        <a href="{{ route('webdadosmcpconnector.profile', ['id' => $connection['user_id']]) }}">{{ $connection['user']->getFullName() }}</a>
                    @else
                        {{ __('Deleted user') }}
                    @endif
                </td>
                <td>
                    {{ $connection['name'] }}
                    <br><span class="text-help">{{ $connection['kind'] == 'app' ? __('App') : __('Personal token') }}@if ($connection['detail']) · {{ $connection['detail'] }}@endif</span>
                </td>
                <td>{{ \Modules\WebdadosMcpConnector\Support\Settings::accessLabel($connection['scopes']) }}</td>
                <td>{{ $connection['since'] ? App\User::dateFormat($connection['since']) : '' }}</td>
                <td>{{ $connection['last_used'] ? App\User::dateFormat($connection['last_used']) : __('Never') }}</td>
                <td>
                    @if ($connection['user'])
                        <form method="POST" action="{{ route('webdadosmcpconnector.profile', ['id' => $connection['user_id']]) }}" onsubmit="return confirm('{{ $connection['kind'] == 'app' ? __('Disconnect this app? It will have to sign in again.') : __('Revoke this token?') }}')">
                            {{ csrf_field() }}
                            <input type="hidden" name="back" value="settings">
                            @if ($connection['kind'] == 'app')
                                <input type="hidden" name="action" value="disconnect"><input type="hidden" name="family" value="{{ $connection['family'] }}">
                                <button type="submit" class="btn btn-default btn-xs">{{ __('Disconnect') }}</button>
                            @else
                                <input type="hidden" name="action" value="revoke_token"><input type="hidden" name="token_id" value="{{ $connection['token_id'] }}">
                                <button type="submit" class="btn btn-default btn-xs">{{ __('Revoke') }}</button>
                            @endif
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
@else
    <p class="text-help">{{ __('No connections.') }}</p>
@endif
