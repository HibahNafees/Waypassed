<?php

namespace App\Http\Middleware;

use App\Support\Vault;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner-only pages (T-240): HTTP Basic auth, user "admin", password from the vault row `waypassed-admin`
 * (or ADMIN_PASSWORD in .env on the server). With no password configured the page does not exist (404).
 */
class AdminOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $password = Vault::get('waypassed-admin', 'password', 'ADMIN_PASSWORD');
        abort_if($password === null || strlen($password) < 12, 404);

        $ok = hash_equals('admin', (string) $request->getUser()) & hash_equals($password, (string) $request->getPassword());
        if (! $ok) {
            return response('Login required.', 401, ['WWW-Authenticate' => 'Basic realm="Waypassed admin", charset="UTF-8"']);
        }

        $response = $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
