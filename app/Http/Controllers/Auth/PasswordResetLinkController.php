<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;
use Illuminate\Support\Facades\Mail;
use App\Mail\ForgotPasswordOtpMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $email = strtolower(trim($request->email ?? ''));
        $request->merge(['email' => $email]);

        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $key = 'reset-send:'.hash('sha256', $email);
        if (!RateLimiter::attempt($key, 3, fn () => true, 600)) {
            return back()->withErrors(['email' => 'Please try again later.']);
        }
        if (!DB::table('users')->where('email', $email)->exists()) {
            return redirect()->route('password.verify-otp-view', ['email' => $email])
                ->with('status', 'If the account exists, a code has been sent.');
        }

        // Generate 6-digit OTP
        $otp = random_int(100000, 999999);

        // Store OTP in database
        DB::table('otps')->updateOrInsert(
            ['email' => $email],
            [
                'code' => Hash::make((string) $otp),
                'expires_at' => now()->addMinutes(10),
                'created_at' => now(),
                'updated_at' => now()
            ]
        );

        // Send Email
        try {
            Mail::to($email)->send(new ForgotPasswordOtpMail($otp));
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to send OTP mail: ' . $e->getMessage());
        }

        return redirect()->route('password.verify-otp-view', ['email' => $email])
            ->with('status', 'If the account exists, a code has been sent.');
    }

    public function verifyOtpView(Request $request): View
    {
        $email = strtolower(trim($request->query('email', session('email', ''))));
        return view('auth.verify-otp', ['email' => $email]);
    }

    public function verifyOtp(Request $request): RedirectResponse
    {
        $email = strtolower(trim($request->email ?? ''));
        $request->merge(['email' => $email]);

        $request->validate([
            'email' => ['required', 'email'],
            'otp' => ['required', 'array', 'size:6'],
            'otp.*' => ['required', 'digits:1'],
        ]);

        $otpCode = implode('', $request->otp);

        $key = 'reset-verify:'.hash('sha256', $email);
        if (!RateLimiter::attempt($key, 5, fn () => true, 600)) {
            return back()->withErrors(['otp' => 'Too many attempts. Please try again later.']);
        }

        $token = DB::transaction(function () use ($email, $otpCode) {
            $record = DB::table('otps')->where('email', $email)
                ->where('expires_at', '>', now())->lockForUpdate()->first();

            if (!$record || !Hash::check($otpCode, $record->code)) {
                return null;
            }

            $token = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $email],
                ['token' => Hash::make($token), 'created_at' => now()]
            );
            DB::table('otps')->where('email', $email)->delete();

            return $token;
        });

        if (!$token) {
            return back()->withInput(['email' => $email])->withErrors(['otp' => 'Invalid or expired OTP code.']);
        }

        RateLimiter::clear($key);

        return redirect()->route('password.reset', ['token' => $token, 'email' => $email]);
    }
}
