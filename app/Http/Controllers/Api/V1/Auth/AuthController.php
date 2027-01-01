<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => 'nullable|string|max:20',
            'password' => 'required|string|min:8|confirmed',
            'device_id' => 'required|string',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'password' => Hash::make($validated['password']),
            'role' => 'student',
            'status' => 'active',
            'active_device_id' => $validated['device_id'],
        ]);

        $token = $user->createToken('student_auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful.',
            'token' => $token,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
                'active_device_id' => $user->active_device_id,
                'allow_multiple_devices' => (bool)$user->allow_multiple_devices,
            ]
        ], 201);
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
            'device_id' => 'required|string',
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if ($user->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is suspended. Please contact support.'
            ], 403);
        }

        // Only enforce single device policy for students if allow_multiple_devices is false
        if ($user->role === 'student' && !$user->allow_multiple_devices) {
            if ($user->active_device_id && $user->active_device_id !== $validated['device_id']) {
                return response()->json([
                    'success' => false,
                    'message' => 'هذا الحساب مسجل على جهاز آخر، يرجى التواصل مع الإدارة'
                ], 403);
            }

            // Register device if not already set
            if (!$user->active_device_id) {
                $user->update(['active_device_id' => $validated['device_id']]);
            }
        }

        $tokenName = $user->role . '_auth_token';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'token' => $token,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
                'active_device_id' => $user->active_device_id,
                'allow_multiple_devices' => (bool)$user->allow_multiple_devices,
            ]
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();
        
        // Remove current token
        $user->currentAccessToken()->delete();

        // NOTE: We DO NOT remove active_device_id here to prevent logging in from another device.

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.'
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        return response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'avatar' => $user->avatar_url ?? $user->avatar,
                'status' => $user->status,
                'active_device_id' => $user->active_device_id,
                'allow_multiple_devices' => (bool)$user->allow_multiple_devices,
            ]
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'avatar' => 'sometimes|nullable',
            'avatar_file' => 'sometimes|nullable|image|max:10240',
            'image' => 'sometimes|nullable|image|max:10240',
            'photo' => 'sometimes|nullable|image|max:10240',
            'password' => 'sometimes|required|string|min:8|confirmed',
        ]);

        if (isset($validated['name'])) {
            $user->name = $validated['name'];
        }

        // Support uploading an actual image file (multipart/form-data)
        $file = $request->file('avatar') ?? $request->file('avatar_file') ?? $request->file('image') ?? $request->file('photo');
        if ($file) {
            $bunnyStorage = app(\App\Services\BunnyStorageService::class);
            $avatarPath = $bunnyStorage->uploadFile($file, 'avatars');
            if ($avatarPath) {
                $user->avatar = $avatarPath;
            }
        } elseif ($request->filled('avatar') && is_string($request->input('avatar'))) {
            $user->avatar = $request->input('avatar');
        }

        if (isset($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'avatar' => $user->avatar_url ?? $user->avatar,
                'status' => $user->status,
                'active_device_id' => $user->active_device_id,
                'allow_multiple_devices' => (bool)$user->allow_multiple_devices,
            ]
        ]);
    }

    public function registerDeviceToken(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'platform' => 'nullable|in:ios,android',
        ]);

        DeviceToken::updateOrCreate(
            ['token' => $validated['token']],
            [
                'user_id' => $request->user()->id,
                'platform' => $validated['platform'] ?? 'android',
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Device token registered successfully.'
        ]);
    }
}
