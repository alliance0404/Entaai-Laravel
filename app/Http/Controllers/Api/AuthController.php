<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\TokenBalance;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;

class AuthController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:64'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($data['email']));

        $user = User::create([
            'name' => trim($data['name']),
            'email' => $email,
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
            'role' => $this->resolveRoleForEmail($email),
        ]);

        $device = Device::create([
            'user_id' => $user->id,
            'name' => 'Default Device',
            'platform' => 'web',
            'device_identifier' => null,
            'embed_token' => $this->generateUniqueEmbedToken(),
            'last_seen_at' => now(),
        ]);

        $this->billing->ensureBalance($user, (int) $device->id);
        $this->billing->expireToFree($user, (int) $device->id);

        $token = $user->createToken('user')->plainTextToken;

        return response()->json([
            'message' => 'User registered successfully.',
            'token' => $token,
            'user' => $user->fresh(),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($data['email']));

        $user = User::where('email', $data['email'])->first();
        if (!$user || !Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $this->maybePromoteSuperAdmin($user);
        $token = $user->createToken('user')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->fresh(),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user(),
        ]);
    }

    public function embedToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'regenerate' => ['sometimes', 'boolean'],
            'device_id' => ['sometimes', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $regenerate = (bool) ($data['regenerate'] ?? false);
        $deviceId = isset($data['device_id']) ? (int) $data['device_id'] : null;

        if ($deviceId !== null) {
            $device = $user->devices()->whereKey($deviceId)->firstOrFail();
        } else {
            $device = $user->devices()
                ->orderByDesc('last_seen_at')
                ->orderByDesc('id')
                ->first();
        }

        if ($device) {
            if (!$this->isValidEmbedToken($device->embed_token) || $regenerate) {
                $device->embed_token = $this->generateUniqueEmbedToken();
                $device->save();
            }

            return response()->json([
                'embed_token' => $device->embed_token,
                'device_id' => $device->id,
            ]);
        }

        if (!$this->isValidEmbedToken($user->embed_token) || $regenerate) {
            $user->embed_token = $this->generateUniqueEmbedToken();
            $user->save();
        }

        return response()->json([
            'embed_token' => $user->embed_token,
        ]);
    }

    private function maybePromoteSuperAdmin(User $user): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $role = $this->resolveRoleForEmail($user->email);

        if ($role === User::ROLE_SUPER_ADMIN) {
            $user->role = $role;
            $user->save();
        }
    }

    private function resolveRoleForEmail(string $email): string
    {
        $normalized = strtolower(trim($email));
        $superAdmins = $this->superAdminEmails();

        if ($superAdmins->contains($normalized)) {
            return User::ROLE_SUPER_ADMIN;
        }

        $hasSuperAdmin = User::query()
            ->where('role', User::ROLE_SUPER_ADMIN)
            ->exists();

        if (!$hasSuperAdmin) {
            return User::ROLE_SUPER_ADMIN;
        }

        return User::ROLE_USER;
    }

    private function superAdminEmails(): Collection
    {
        $value = (string) env('SUPER_ADMIN_EMAILS', '');
        if ($value === '') {
            return collect();
        }

        return collect(preg_split('/[;,]/', $value))
            ->map(fn($item) => strtolower(trim((string) $item)))
            ->filter()
            ->values();
    }

    private function generateUniqueEmbedToken(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $token = Str::random(6);

            $existsOnDevice = Device::query()->where('embed_token', $token)->exists();
            $existsOnUser = User::query()->where('embed_token', $token)->exists();

            if (!$existsOnDevice && !$existsOnUser) {
                return $token;
            }
        }

        for ($i = 0; $i < 10; $i++) {
            $token = Str::random(7);
            $existsOnDevice = Device::query()->where('embed_token', $token)->exists();
            $existsOnUser = User::query()->where('embed_token', $token)->exists();
            if (!$existsOnDevice && !$existsOnUser) {
                return $token;
            }
        }

        return Str::upper(Str::random(7));
    }

    private function isValidEmbedToken(?string $token): bool
    {
        if (!is_string($token)) {
            return false;
        }
        return (bool) preg_match('/^[A-Za-z0-9]{6,7}$/', $token);
    }
}
