<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ArticleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Exceptions\TokenBlacklistedException;
use Tymon\JWTAuth\Exceptions\TokenExpiredException;
use Tymon\JWTAuth\Exceptions\TokenInvalidException;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    private const COOKIE = 'jwt_token';

    /** Build the JWT cookie (Secure only when the request is really https). */
    private function jwtCookie(Request $request, string $token)
    {
        return cookie(
            self::COOKIE,
            $token,
            (int) config('jwt.ttl', 60),  // minutes
            '/',                          // path "/" so /admin/* receives it
            null,
            $request->isSecure(),         // false on http, otherwise browser drops it
            true,                         // httpOnly
            false,
            'Lax'
        );
    }

    private function forgetCookie()
    {
        return cookie()->forget(self::COOKIE, '/');
    }

    public function login(Request $request, ArticleService $articleService)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        try {
            if (! $token = JWTAuth::attempt($credentials)) {
                Log::warning('Login failed: invalid credentials', [
                    'email' => $credentials['email'],
                    'ip'    => $request->ip(),
                ]);

                return back()
                    ->withInput()
                    ->withErrors(['email' => 'Invalid email or password.']);
            }

            $user = JWTAuth::user();
            $articleService->linkSubmissionsAndAssignAuthorRole($user);

            Log::info('Login successful', [
                'email' => $credentials['email'],
                'ip'    => $request->ip(),
            ]);

            // Drop any stale "intended" URL (e.g. /admin/login) so we always land on the dashboard.
            $request->session()->forget('url.intended');

            return redirect()
                ->route('admin.dashboard')
                ->with('success', 'Login successful.')
                ->withCookie($this->jwtCookie($request, $token));
        } catch (JWTException $e) {
            Log::error('Login: could not create token - ' . $e->getMessage(), [
                'email' => $credentials['email'] ?? null,
            ]);

            return back()
                ->withInput()
                ->withErrors(['email' => 'Could not create token. Please try again.']);
        }
    }

    public function register(Request $request, ArticleService $articleService)
    {
        $data = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        try {
            $user = User::create([
                'name'     => $data['name'],
                'email'    => $data['email'],
                'password' => Hash::make($data['password']),
            ]);

            $articleService->linkSubmissionsAndAssignAuthorRole($user);

            Log::info('New user registered', [
                'email' => $user->email,
                'ip'    => $request->ip(),
            ]);

            $token = JWTAuth::fromUser($user);

            $request->session()->forget('url.intended');

            return redirect()
                ->route('admin.dashboard')
                ->with('success', 'Account created successfully. Welcome!')
                ->withCookie($this->jwtCookie($request, $token));
        } catch (\Exception $e) {
            Log::error('Registration failed: ' . $e->getMessage(), [
                'email' => $data['email'] ?? null,
            ]);

            return back()
                ->withInput()
                ->with('error', 'Registration failed. Please try again.');
        }
    }

    public function logout(Request $request)
    {
        try {
            $token = $request->cookie(self::COOKIE);

            if (! $token) {
                Log::warning('Logout attempted with no token cookie present', [
                    'ip' => $request->ip(),
                ]);

                return response()
                    ->json(['status' => false, 'message' => 'Token not found.'], 401)
                    ->withCookie($this->forgetCookie());
            }

            JWTAuth::setToken($token)->invalidate();

            Log::info('Logout successful', ['ip' => $request->ip()]);

            return response()
                ->json(['status' => true, 'message' => 'Logged out successfully.'])
                ->withCookie($this->forgetCookie());
        } catch (TokenExpiredException | TokenBlacklistedException $e) {
            Log::info('Logout: token already expired/blacklisted', ['ip' => $request->ip()]);

            return response()
                ->json(['status' => true, 'message' => 'Logged out successfully.'])
                ->withCookie($this->forgetCookie());
        } catch (TokenInvalidException $e) {
            Log::warning('Logout: invalid token - ' . $e->getMessage(), ['ip' => $request->ip()]);

            return response()
                ->json(['status' => false, 'message' => 'Invalid token.'], 401)
                ->withCookie($this->forgetCookie());
        } catch (\Exception $e) {
            Log::error('Logout failed: ' . $e->getMessage(), ['ip' => $request->ip()]);

            return response()->json([
                'status'  => false,
                'message' => 'Logout failed.',
            ], 500);
        }
    }
}