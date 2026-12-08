@extends('layouts.app')

@section('title', __('Connect an app'))

@section('content')
<div class="container">
    <div class="row">
        <div class="col-md-6 col-md-offset-3">
            <div class="panel panel-default panel-shaded margin-top">
                <div class="panel-body">
                    <h3 class="margin-top-0">{{ __('Connect :app to FreeScout', ['app' => $client->name]) }}</h3>

                    <p>{{ __(':app wants to use FreeScout as you, :name (:email). It will see only what you can see, with your permissions.', ['app' => $client->name, 'name' => $user->getFullName(), 'email' => $user->email]) }}</p>

                    <div class="alert alert-info">
                        @if ($client->documentHost())
                            {{ __('App published by:') }} <strong>{{ $client->documentHost() }}</strong><br>
                        @endif
                        {{ __('After you allow it, access is sent to:') }}
                        <strong>{{ implode(', ', $client->redirectHosts()) }}</strong><br>
                        <small>{{ __('If you do not recognise this address, cancel.') }}</small>
                    </div>

                    <form method="POST" action="{{ route('webdadosmcpconnector.authorize') }}">
                        {{ csrf_field() }}
                        @foreach ($params as $key => $value)
                            @if ($value !== null && !is_array($value))
                                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                            @endif
                        @endforeach

                        <p><strong>{{ __('Allow it to:') }}</strong></p>

                        <div class="checkbox">
                            <label>
                                <input type="checkbox" checked disabled>
                                {{ __('Read the mailboxes, conversations and customers you can see.') }}
                            </label>
                        </div>

                        @if (in_array('write', $offered))
                            <div class="checkbox">
                                <label>
                                    <input type="checkbox" name="scopes[]" value="write" @if (in_array('write', $requested)) checked @endif>
                                    {{ __('Add notes, save reply drafts and new conversations as drafts, change the status and assignee of conversations, move them to another mailbox, merge them (a merge cannot be undone), and delete them (they can be restored from the Deleted folder). Nothing is emailed to customers.') }}
                                </label>
                            </div>
                        @endif

                        @if (in_array('send', $offered))
                            <div class="checkbox">
                                <label>
                                    <input type="checkbox" name="scopes[]" value="send" @if (in_array('send', $requested)) checked @endif>
                                    <strong>{{ __('Send emails to customers on your behalf: replies, and new conversations.') }}</strong>
                                </label>
                            </div>
                        @endif

                        <div class="margin-top">
                            <button type="submit" name="decision" value="allow" class="btn btn-primary">{{ __('Allow') }}</button>
                            <button type="submit" name="decision" value="deny" class="btn btn-link">{{ __('Cancel') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
