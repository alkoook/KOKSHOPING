<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EnsureMasterInstallation
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('kokshoping.installation') !== 'master') {
            return $next($request);
        }

        $database = config('kokshoping.master.database');
        $username = config('kokshoping.master.database_user');
        $connection = config('database.connections.mysql');
        if (! is_string($database) || preg_match('/^[A-Za-z0-9_]+$/', $database) !== 1
            || ! is_string($username) || preg_match('/^[A-Za-z0-9_]+$/', $username) !== 1
            || in_array($database, ['u767871946_kokilo', 'u767871946_kokilo_branch2'], true)
            || $username === 'u767871946_kokilo_v2'
            || config('database.default') !== 'mysql'
            || ! is_array($connection) || ($connection['database'] ?? null) !== $database
            || ($connection['username'] ?? null) !== $username || ! empty($connection['url'])
            || ! in_array($connection['host'] ?? null, ['localhost', '127.0.0.1', '::1'], true)
            || ! empty($connection['unix_socket']) || ! empty($connection['read']) || ! empty($connection['write'])
            || config('session.cookie') !== 'kokilo_master_session'
            || ! in_array(config('session.driver'), ['database', 'file', 'array'], true)
            || ! in_array(config('cache.default'), ['database', 'file', 'array'], true)
            || ! in_array(config('queue.default'), ['database', 'sync'], true)
            || (app()->isProduction() && (config('session.driver') !== 'database' || config('cache.default') !== 'database' || config('queue.default') !== 'database'))
            || ! in_array(config('session.domain'), [null, ''], true)
            || ! in_array(config('session.connection'), [null, '', 'mysql'], true)
            || ! in_array(config('cache.stores.database.connection'), [null, '', 'mysql'], true)
            || ! in_array(config('cache.stores.database.lock_connection'), [null, '', 'mysql'], true)
            || ! in_array(config('queue.connections.database.connection'), [null, '', 'mysql'], true)
            || config('queue.failed.database') !== 'mysql'
            || config('queue.batching.database') !== 'mysql') {
            abort(503, 'الخدمة غير متاحة حالياً.');
        }

        try {
            $identity = DB::connection('mysql')->selectOne('SELECT DATABASE() AS selected_database, CURRENT_USER() AS selected_user');
        } catch (Throwable) {
            abort(503, 'الخدمة غير متاحة حالياً.');
        }
        if (($identity->selected_database ?? null) !== $database
            || explode('@', (string) ($identity->selected_user ?? ''), 2)[0] !== $username) {
            abort(503, 'الخدمة غير متاحة حالياً.');
        }

        return $next($request);
    }
}
