<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfileSettingsService
{
    public function update(Request $request, User $user)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif', 'max:2048'],
            'current_password' => ['nullable', 'string'],
            'password' => ['nullable', 'string', 'confirmed', 'min:8'],
            'two_factor_enabled' => ['nullable', Rule::in(['0', '1', 'on', 'off', true, false])],
        ]);

        $emailChanged = isset($data['email']) && $data['email'] !== $user->email;
        $twoFactor = $request->has('two_factor_enabled')
            ? $request->boolean('two_factor_enabled') : (bool) $user->two_factor_enabled;
        $twoFactorChanged = $twoFactor !== (bool) $user->two_factor_enabled;

        if ($emailChanged || $twoFactorChanged || !empty($data['password'])) {
            if (!Hash::check($data['current_password'] ?? '', $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Current password is required for security changes.']);
            }
        }

        $oldImage = $user->image;
        $newImage = null;
        $storage = Storage::disk('public');

        try {
            if ($request->hasFile('image')) {
                $newImage = $request->file('image')->store('profile', 'public');
                if (!$newImage) {
                    throw new \RuntimeException('Profile image storage failed.');
                }
                $user->image = $newImage;
            }

            if (isset($data['name'])) {
                $user->name = $data['name'];
            }
            if ($emailChanged) {
                $user->email = $data['email'];
                $user->email_verified_at = null;
            }
            $user->two_factor_enabled = $twoFactor;
            if ($twoFactorChanged || $emailChanged || !empty($data['password'])) {
                $user->two_factor_code = null;
                $user->two_factor_expires_at = null;
            }
            if (!empty($data['password'])) {
                $user->password = Hash::make($data['password']);
            }
            $user->saveOrFail();
        } catch (\Throwable $e) {
            if ($newImage) {
                $storage->delete($newImage);
            }
            report($e);
            return back()->with('error', 'Unable to update settings.');
        }

        if ($newImage && $oldImage && $oldImage !== $newImage && str_starts_with($oldImage, 'profile/')) {
            $storage->delete($oldImage);
        }

        if ($emailChanged) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (\Throwable $e) {
                report($e);
                return back()->with('error', 'Email updated, but verification could not be sent. Please request a new verification email.');
            }
        }

        return back()->with('success', 'Settings updated successfully!');
    }
}
