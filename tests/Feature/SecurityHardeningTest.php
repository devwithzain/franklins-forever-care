<?php

use App\Models\User;

it('rejects malformed reset OTP digits', function () {
    $user = User::factory()->create();
    $this->postJson(route('password.verify-otp'), [
        'email' => $user->email,
        'otp' => ['12', '2', '3', '4', '5', '6'],
    ])->assertUnprocessable()->assertJsonValidationErrors('otp.0');
});

it('rejects malformed two factor digits', function () {
    $this->postJson(route('2fa.verify'), [
        'otp' => ['x', '2', '3', '4', '5', '6'],
    ])->assertUnprocessable()->assertJsonValidationErrors('otp.0');
});

it('rate limits two factor verification', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson(route('2fa.verify'), ['otp' => []])->assertUnprocessable();
    }
    $this->postJson(route('2fa.verify'), ['otp' => []])->assertStatus(429);
});

it('requires authentication for booking return endpoints', function () {
    $this->get(route('service.booking.success', ['id' => 1]))->assertRedirect(route('login'));
    $this->get(route('service.booking.cancel', ['id' => 1]))->assertRedirect(route('login'));
});

it('stores reset OTPs as hashes and consumes them once', function () {
    \Illuminate\Support\Facades\Mail::fake();
    $user = User::factory()->create();
    $this->post(route('password.email'), ['email' => $user->email])->assertRedirect();
    $record = \Illuminate\Support\Facades\DB::table('otps')->where('email', $user->email)->first();
    expect(strlen($record->code))->toBeGreaterThan(6);

    \Illuminate\Support\Facades\DB::table('otps')->where('email', $user->email)->update([
        'code' => \Illuminate\Support\Facades\Hash::make('123456'),
    ]);
    $payload = ['email' => $user->email, 'otp' => str_split('123456')];
    $this->post(route('password.verify-otp'), $payload)->assertRedirect();
    $this->assertDatabaseMissing('otps', ['email' => $user->email]);
    $this->post(route('password.verify-otp'), $payload)->assertSessionHasErrors('otp');
});

it('consumes a valid two factor challenge once', function () {
    $user = User::factory()->create([
        'email_verified_at' => now(),
        'two_factor_enabled' => true,
        'two_factor_code' => \Illuminate\Support\Facades\Hash::make('123456'),
        'two_factor_expires_at' => now()->addMinutes(10),
    ]);
    $this->withSession(['2fa_user_id' => $user->id])
        ->post(route('2fa.verify'), ['otp' => str_split('123456')])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->two_factor_code)->toBeNull();
});
