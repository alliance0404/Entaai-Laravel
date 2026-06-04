<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeviceProductPreRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminDeviceProductPreRegistrationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DeviceProductPreRegistration::query()
            ->with([
                'user',
                'product:id,name,price,discount_percent,stock',
            ])
            ->latest('id');

        if ($request->filled('device_product_id')) {
            $query->where('device_product_id', (int) $request->integer('device_product_id'));
        }
        if ($request->filled('is_converted')) {
            $query->where('is_converted', (bool) $request->boolean('is_converted'));
        }

        $rows = $query->get()->map(static function (DeviceProductPreRegistration $item): array {
            return [
                'id' => $item->id,
                'user_id' => $item->user_id,
                'device_product_id' => $item->device_product_id,
                'locked_unit_price' => (float) $item->locked_unit_price,
                'currency' => $item->currency ?: 'SAR',
                'is_converted' => (bool) $item->is_converted,
                'converted_at' => optional($item->converted_at)->toISOString(),
                'created_at' => optional($item->created_at)->toISOString(),
                'updated_at' => optional($item->updated_at)->toISOString(),
                'user' => $item->user ? [
                    'id' => $item->user->id,
                    'name' => $item->user->name,
                    'email' => $item->user->email,
                    'phone' => $item->user->phone
                        ?? $item->user->phone_number
                        ?? $item->user->mobile
                        ?? null,
                ] : null,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'price' => $item->product->price != null ? (float) $item->product->price : null,
                    'discount_percent' => $item->product->discount_percent != null ? (float) $item->product->discount_percent : null,
                    'stock' => (int) $item->product->stock,
                ] : null,
            ];
        })->values();

        return response()->json($rows);
    }
}
