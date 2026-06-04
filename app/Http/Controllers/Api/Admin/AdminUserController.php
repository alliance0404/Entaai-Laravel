<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\Billing\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    public function __construct(private readonly BillingService $billing)
    {
    }

    public function index(): JsonResponse
    {
        $users = User::query()
            ->with(['subscription.plan'])
            ->withCount('devices')
            ->orderByDesc('id')
            ->get();

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['nullable', 'string', Rule::in([User::ROLE_USER, User::ROLE_SUPER_ADMIN])],
            'max_agents_override' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'] ?? User::ROLE_USER,
            'max_agents_override' => $data['max_agents_override'] ?? null,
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

        return response()->json(['user' => $user], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'role' => ['sometimes', 'string', Rule::in([User::ROLE_USER, User::ROLE_SUPER_ADMIN])],
            'max_agents_override' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        if (
            array_key_exists('role', $data)
            && $request->user()
            && $request->user()->id === $user->id
            && $data['role'] !== User::ROLE_SUPER_ADMIN
        ) {
            return response()->json(['detail' => 'You cannot demote your own account.'], 403);
        }

        $user->fill($data)->save();

        return response()->json(['user' => $user]);
    }

    public function rechargeTokens(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'balance_sar' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = (string) $data['balance_sar'];
        $balance = $this->billing->applyRecharge($user, $amount, $data['reason'] ?? 'admin_recharge');

        return response()->json([
            'balance_sar' => $balance->balance_sar,
        ]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($request->user() && $request->user()->id === $user->id) {
            return response()->json(['detail' => 'You cannot delete your own account.'], 403);
        }
        if ($user->role === User::ROLE_SUPER_ADMIN) {
            return response()->json(['detail' => 'You cannot delete a super admin account.'], 403);
        }

        $user->delete();

        return response()->json(['status' => 'ok']);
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
}
