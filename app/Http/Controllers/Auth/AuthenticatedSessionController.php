<?php

namespace App\Http\Controllers\Auth;

use Illuminate\View\View;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\RedirectResponse;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use App\Mail\TwoFactorMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class AuthenticatedSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = Auth::user();

        if (! $user->hasVerifiedEmail()) {
            Auth::logout();
            return redirect()->route('login')
                ->withInput(['email' => $request->email])
                ->withErrors([
                    'email' => 'Your email address is not verified. Please check your inbox and verify your email before logging in.',
                ]);
        }

        if ($user->two_factor_enabled) {
            $request->session()->forget('2fa_user_id');
            Auth::logout();
            $request->session()->regenerate();
            $code = random_int(100000, 999999);

            $user->update([
                'two_factor_code' => Hash::make($code),
                'two_factor_expires_at' => now()->addMinutes(10),
            ]);

            try {
                Mail::to($user->email)->send(new TwoFactorMail($code));
            } catch (\Exception $e) {
                report($e);
                return redirect()->route('login')->withErrors(['email' => 'Unable to send verification code. Please try again.']);
            }
            $request->session()->put('2fa_user_id', $user->id);

            return redirect()->route('2fa.view');
        }

        $request->session()->regenerate();

        return $this->redirectUser($user);
    }

    public function twoFactorView(): View
    {
        return view('auth.verify-2fa');
    }

    public function verifyTwoFactor(Request $request): RedirectResponse
    {
        $request->validate([
            'otp' => ['required', 'array', 'size:6'],
            'otp.*' => ['required', 'digits:1'],
        ]);

        $userId = $request->session()->get('2fa_user_id');
        if (!$userId) {
            return redirect()->route('login');
        }

        $key = '2fa-verify:'.$userId;
        if (!RateLimiter::attempt($key, 5, fn () => true, 600)) {
            return back()->withErrors(['otp' => 'Too many attempts. Please try again later.']);
        }

        $otpCode = implode('', $request->otp);
        $user = DB::transaction(function () use ($userId, $otpCode) {
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if (!$user || !$user->hasVerifiedEmail() || !$user->two_factor_enabled ||
                !$user->two_factor_code || !$user->two_factor_expires_at ||
                now()->gte($user->two_factor_expires_at) ||
                !Hash::check($otpCode, $user->two_factor_code)) {
                return null;
            }

            $user->update([
                'two_factor_code' => null,
                'two_factor_expires_at' => null,
            ]);

            return $user;
        });

        if (!$user) {
            return back()->withErrors(['otp' => 'Invalid or expired verification code.']);
        }

        RateLimiter::clear($key);
        Auth::login($user);
        $request->session()->forget('2fa_user_id');
        $request->session()->regenerate();

        return $this->redirectUser($user);
    }

    protected function redirectUser($user)
    {
        if ($user->role === 'admin') {
            return redirect()->intended(route('admin.dashboard'));
        }

        if ($user->role === 'employee') {
            return redirect()->intended(route('employee.dashboard'));
        }

        if ($user->role === 'client') {
            return redirect()->intended(route('client.dashboard'));
        }

        return redirect()->intended('/dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
