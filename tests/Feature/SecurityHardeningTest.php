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
