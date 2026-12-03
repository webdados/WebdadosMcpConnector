<?php

namespace Modules\WebdadosMcpConnector\Support;

use App\Http\Controllers\ConversationsController;
use App\User;
use Illuminate\Http\Request;

/**
 * Runs one of FreeScout's own conversation actions (ConversationsController::ajax()) as the
 * connected user, with the same parameters the web interface posts.
 *
 * Writes go through core instead of copies of its logic, so permissions, history entries,
 * events and every other module's hooks behave exactly as when the user clicks in FreeScout.
 */
class CoreAjax
{
    /**
     * @return array The decoded JSON response: status ("success" or "error"), msg, and the
     *               action's own fields.
     */
    public static function call(User $user, $action, array $params)
    {
        $request = Request::create('/conversation/ajax', 'POST', array_merge($params, ['action' => $action]));
        $request->setUserResolver(function () use ($user) {
            return $user;
        });

        // Code that reads request() or the Request facade must see this request, not ours.
        $app = app();
        $previous = $app->bound('request') ? $app->make('request') : null;
        $app->instance('request', $request);
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        auth()->setUser($user);

        try {
            $response = $app->make(ConversationsController::class)->ajax($request);
        } finally {
            if ($previous) {
                $app->instance('request', $previous);
                \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
            }
        }

        $data = json_decode((string) $response->getContent(), true);

        return is_array($data) ? $data : ['status' => 'error', 'msg' => 'Unexpected response from FreeScout.'];
    }

    public static function succeeded(array $response)
    {
        return ($response['status'] ?? '') === 'success';
    }
}
