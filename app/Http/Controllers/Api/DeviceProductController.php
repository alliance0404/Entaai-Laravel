<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceProduct;
use App\Models\DeviceProductPreRegistration;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class DeviceProductController extends Controller
{
    public function index(): JsonResponse
    {
        $products = DeviceProduct::query()->orderBy('id')->get();

        return response()->json(
            $products
                ->map(fn (DeviceProduct $product) => $this->serializeProduct($product))
                ->values()
        );
    }

    public function show(DeviceProduct $deviceProduct): JsonResponse
    {
        $status = null;
        $user = request()->user();
        if ($user instanceof User) {
            $status = $this->resolveUserPreRegistrationStatus($deviceProduct, $user);
        }

        return response()->json([
            ...$this->serializeProduct($deviceProduct),
            'pre_order' => $status,
            'pre_registration' => $status,
        ]);
    }

    public function preOrder(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        return $this->preRegister($request, $deviceProduct);
    }

    public function preRegister(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user) {
            return response()->json(['detail' => 'Unauthorized.'], 401);
        }

        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:64'],
        ]);
        $missingPreOrder = $this->missingUserFields($user, ['phone']);
        if (!empty($missingPreOrder)) {
            $provided = $this->normalizeProfileData($data);
            $stillMissing = array_values(array_filter($missingPreOrder, static fn (string $field) => !filled($provided[$field] ?? null)));
            if (!empty($stillMissing)) {
                return response()->json([
                    'detail' => 'Missing required profile fields for pre-order.',
                    'missing_fields' => $stillMissing,
                ], 422);
            }
            $this->fillMissingUserFields($user, $provided);
        }

        try {
            $lockedPrice = $this->resolveEffectivePrice($deviceProduct);
            $registration = DeviceProductPreRegistration::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'device_product_id' => $deviceProduct->id,
                ],
                [
                    'locked_unit_price' => $lockedPrice,
                    'currency' => 'SAR',
                ]
            );
        } catch (\Throwable $exception) {
            Log::error('device_preregister_failed', [
                'user_id' => $user->id,
                'device_product_id' => $deviceProduct->id,
                'error' => $exception->getMessage(),
            ]);
            return response()->json([
                'detail' => 'Pre-order failed. Please contact support.',
                'error' => $exception->getMessage(),
            ], 500);
        }

        $this->sendPreRegistrationMail($user);
        $status = $this->serializePreRegistrationStatus($deviceProduct, $registration);

        return response()->json([
            'status' => 'ok',
            'pre_order' => $status,
            'pre_registration' => $status,
        ], 201);
    }

    public function preRegisterStatus(DeviceProduct $deviceProduct): JsonResponse
    {
        /** @var User|null $user */
        $user = request()->user();
        if (!$user) {
            return response()->json(['detail' => 'Unauthorized.'], 401);
        }

        return response()->json($this->resolveUserPreRegistrationStatus($deviceProduct, $user));
    }

    public function preOrderStatus(DeviceProduct $deviceProduct): JsonResponse
    {
        return $this->preRegisterStatus($deviceProduct);
    }

    public function cancelPreRegister(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user) {
            return response()->json(['detail' => 'Unauthorized.'], 401);
        }

        DeviceProductPreRegistration::query()
            ->where('user_id', $user->id)
            ->where('device_product_id', $deviceProduct->id)
            ->delete();

        return response()->json([
            'status' => 'ok',
            'pre_order' => [
                'is_pre_ordered' => false,
                'is_pre_registered' => false,
                'go_to_payment' => false,
                'locked_unit_price' => null,
                'currency' => 'SAR',
            ],
            'pre_registration' => [
                'is_pre_ordered' => false,
                'is_pre_registered' => false,
                'go_to_payment' => false,
                'locked_unit_price' => null,
                'currency' => 'SAR',
            ],
        ]);
    }

    public function cancelPreOrder(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        return $this->cancelPreRegister($request, $deviceProduct);
    }

    public function order(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1'],
            'phone' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:255'],
            'zip' => ['nullable', 'string', 'max:64'],
            'city' => ['nullable', 'string', 'max:128'],
            'state' => ['nullable', 'string', 'max:128'],
            'country' => ['nullable', 'string', 'max:128'],
        ]);
        $quantity = (int) ($data['quantity'] ?? 1);

        /** @var User|null $user */
        $user = $request->user();
        if ($user instanceof User) {
            $required = ['phone', 'address', 'zip', 'city', 'state', 'country'];
            $missing = $this->missingUserFields($user, $required);
            if (!empty($missing)) {
                $provided = $this->normalizeProfileData($data);
                $stillMissing = array_values(array_filter($missing, static fn (string $field) => !filled($provided[$field] ?? null)));
                if (!empty($stillMissing)) {
                    return response()->json([
                        'detail' => 'Missing required profile fields for purchase.',
                        'missing_fields' => $stillMissing,
                    ], 422);
                }
                $this->fillMissingUserFields($user, $provided);
            }
        }

        $result = DB::transaction(function () use ($deviceProduct, $quantity) {
            $product = DeviceProduct::query()->whereKey($deviceProduct->id)->lockForUpdate()->first();
            if (!$product) {
                return ['status' => 'missing'];
            }
            if ($product->stock < $quantity) {
                return ['status' => 'insufficient', 'stock' => $product->stock];
            }
            $product->stock = max(0, $product->stock - $quantity);
            $product->save();
            return ['status' => 'ok', 'stock' => $product->stock, 'product' => $product];
        });

        if ($result['status'] === 'missing') {
            return response()->json(['detail' => 'Product not found.'], 404);
        }
        if ($result['status'] === 'insufficient') {
            return response()->json([
                'detail' => 'Insufficient stock for this order.',
                'stock' => $result['stock'],
            ], 409);
        }

        if ($user instanceof User) {
            DeviceProductPreRegistration::query()
                ->where('user_id', $user->id)
                ->where('device_product_id', $deviceProduct->id)
                ->update([
                    'is_converted' => true,
                    'converted_at' => now(),
                ]);
        }

        return response()->json([
            'status' => 'ok',
            'stock' => $result['stock'],
            'effective_price' => $this->resolveEffectivePrice($deviceProduct),
        ]);
    }

    private function normalizeProfileData(array $payload): array
    {
        $fields = ['phone', 'address', 'zip', 'city', 'state', 'country'];
        $normalized = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            $value = is_string($payload[$field]) ? trim($payload[$field]) : $payload[$field];
            $normalized[$field] = $value === '' ? null : $value;
        }
        return $normalized;
    }

    private function missingUserFields(User $user, array $fields): array
    {
        return array_values(array_filter($fields, static fn (string $field): bool => !filled($user->{$field})));
    }

    private function fillMissingUserFields(User $user, array $provided): void
    {
        $dirty = false;
        foreach (['phone', 'address', 'zip', 'city', 'state', 'country'] as $field) {
            if (filled($user->{$field})) {
                continue;
            }
            if (!filled($provided[$field] ?? null)) {
                continue;
            }
            $user->{$field} = $provided[$field];
            $dirty = true;
        }
        if ($dirty) {
            $user->save();
        }
    }

    private function resolveEffectivePrice(DeviceProduct $product): float
    {
        $basePrice = max(0.0, (float) ($product->price ?? 0));
        $discount = (float) ($product->discount_percent ?? 0);
        if ($discount <= 0) {
            return round($basePrice, 2);
        }

        $discount = min(100.0, max(0.0, $discount));
        $effective = $basePrice * (1 - ($discount / 100.0));
        return round(max(0.0, $effective), 2);
    }

    private function serializeProduct(DeviceProduct $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'price' => $product->price != null ? (float) $product->price : null,
            'discount_percent' => $product->discount_percent != null ? (float) $product->discount_percent : null,
            'effective_price' => $this->resolveEffectivePrice($product),
            'pre_order_starts_at' => optional($product->pre_order_starts_at)->toISOString(),
            'pre_order_duration_minutes' => $product->pre_order_duration_minutes != null ? (int) $product->pre_order_duration_minutes : null,
            'pre_order_offer_days' => $product->pre_order_offer_days != null ? (int) $product->pre_order_offer_days : null,
            'image_url' => $product->image_url,
            'images' => $product->images,
            'is_available' => ((int) $product->stock) > 0,
            'stock' => (int) $product->stock,
        ];
    }

    private function resolveUserPreRegistrationStatus(DeviceProduct $deviceProduct, User $user): array
    {
        $registration = DeviceProductPreRegistration::query()
            ->where('user_id', $user->id)
            ->where('device_product_id', $deviceProduct->id)
            ->first();

        if (!$registration) {
            return [
                'is_pre_ordered' => false,
                'is_pre_registered' => false,
                'go_to_payment' => false,
                'locked_unit_price' => null,
                'currency' => 'SAR',
            ];
        }

        return $this->serializePreRegistrationStatus($deviceProduct, $registration);
    }

    private function serializePreRegistrationStatus(
        DeviceProduct $deviceProduct,
        DeviceProductPreRegistration $registration
    ): array {
        $isAvailable = ((int) $deviceProduct->stock) > 0;

        return [
            'is_pre_ordered' => true,
            'is_pre_registered' => true,
            'go_to_payment' => $isAvailable,
            'locked_unit_price' => (float) $registration->locked_unit_price,
            'currency' => $registration->currency ?: 'SAR',
            'created_at' => optional($registration->created_at)->toISOString(),
            'is_converted' => (bool) $registration->is_converted,
        ];
    }

    private function sendPreRegistrationMail(User $user): void
    {
        if (empty($user->email)) {
            return;
        }

        $subject = 'تهانينا! أنت الآن في مقدمة العصر الذكي.';
        $body = implode("\n\n", [
            'رائع! لقد حجزت مكانك ضمن القائمة الحصرية للحصول على جهاز ENTAAI.',
            'لقد ضمنت الآن:',
            'الأولوية في استلام الجهاز عند الإطلاق.',
            'هدية الحجز المسبق: سنة كاملة من الاشتراك المجاني في نظام ENTAAI لبناء وكلائك الصوتيين بدون كود.',
            'ترقب رسالة منا:',
            'سنرسل لك تفاصيل إتمام الحجز عبر رقم الواتساب الذي زودتنا به قريبًا جدًا.',
            'شكرًا لكونك جزءًا من مستقبل الذكاء الاصطناعي.',
            'فريق ENTAAI',
        ]);

        $sendgridKey = (string) config('services.sendgrid.api_key');
        $fromAddress = (string) (config('services.sendgrid.from') ?: config('mail.from.address'));
        $fromName = (string) (config('mail.from.name') ?: 'ENTAAI');

        if ($sendgridKey !== '' && $fromAddress !== '') {
            try {
                $response = Http::withToken($sendgridKey)
                    ->acceptJson()
                    ->post('https://api.sendgrid.com/v3/mail/send', [
                        'personalizations' => [[
                            'to' => [[
                                'email' => $user->email,
                                'name' => $user->name ?: null,
                            ]],
                        ]],
                        'from' => [
                            'email' => $fromAddress,
                            'name' => $fromName,
                        ],
                        'subject' => $subject,
                        'content' => [[
                            'type' => 'text/plain',
                            'value' => $body,
                        ]],
                    ]);

                if ($response->successful()) {
                    return;
                }

                Log::warning('device_preregistration_mail_failed', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => 'sendgrid_api_failed',
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            } catch (\Throwable $exception) {
                Log::warning('device_preregistration_mail_failed', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $exception->getMessage(),
                ]);
            }
            return;
        }

        try {
            Mail::raw($body, static function ($message) use ($user, $subject, $fromAddress, $fromName): void {
                if ($fromAddress !== '') {
                    $message->from($fromAddress, $fromName);
                }
                $message->to($user->email)->subject($subject);
            });
        } catch (\Throwable $exception) {
            Log::warning('device_preregistration_mail_failed', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
