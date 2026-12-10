<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

class JwtWebMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $token = $request->cookie('jwt_token');

            if (! $token) {
                Log::warning('JwtWebMiddleware: no jwt_token cookie', [
                    'path' => $request->path(),
                    'ip'   => $request->ip(),
                ]);

                $this->rememberIntended($request);

                return redirect()->route('login');
            }

            /** @var \App\Models\User|false $user */
            $user = JWTAuth::setToken($token)->authenticate();

            // authenticate() returns false if the user row no longer exists
            if (! $user) {
                return $this->logoutRedirect();
            }

            // Make auth()->user(), $request->user() and permission:* middleware work
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);

            View::share('authUser', $user);
            View::share('authUserRoles', $user->getRoleNames()->toArray());
            View::share('authUserPerms', $user->getAllPermissions()->pluck('name')->toArray());
        } catch (JWTException $e) {
            Log::warning('JwtWebMiddleware: ' . $e->getMessage(), [
                'path' => $request->path(),
                'ip'   => $request->ip(),
            ]);

            return $this->logoutRedirect();
        }

        return $next($request);
    }

    /**
     * Only remember real, named GET pages. Unknown URLs (hit by the
     * /admin/{any} fallback, which has no name) and login URLs are ignored,
     * so after login the user never lands on a 404 like /admin/login.
     */
    private function rememberIntended(Request $request): void
    {
        if (! $request->isMethod('get') || $request->expectsJson()) {
            return;
        }

        if (! $request->route() || ! $request->route()->getName()) {
            return;
        }

        if (str_contains($request->path(), 'login')) {
            return;
        }

        session()->put('url.intended', $request->fullUrl());
    }

    private function logoutRedirect()
    {
        return redirect()
            ->route('login')
            ->withCookie(cookie()->forget('jwt_token', '/'));
    }
}