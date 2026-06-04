<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeviceProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminDeviceProductController extends Controller
{
    public function index(): JsonResponse
    {
        $products = DeviceProduct::query()->orderBy('id')->get();

        return response()->json($products);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pre_order_starts_at' => ['nullable', 'date'],
            'pre_order_duration_minutes' => ['nullable', 'integer', 'min:1'],
            'pre_order_offer_days' => ['nullable', 'integer', 'min:1'],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'image' => ['nullable', 'file', 'image', 'max:5120'],
            'images' => ['nullable', 'array'],
            'images.*' => ['file', 'image', 'max:5120'],
            'stock' => ['nullable', 'integer', 'min:0'],
        ]);

        $images = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images', []) as $file) {
                $path = $file->store('device-products', 'public');
                $images[] = Storage::disk('public')->url($path);
            }
        }
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('device-products', 'public');
            $data['image_url'] = Storage::disk('public')->url($path);
            if (empty($images)) {
                $images[] = $data['image_url'];
            }
        }
        if (!empty($images)) {
            $data['images'] = $images;
            if (empty($data['image_url'])) {
                $data['image_url'] = $images[0];
            }
        }

        $product = DeviceProduct::create($data);

        return response()->json(['product' => $product], 201);
    }

    public function update(Request $request, DeviceProduct $deviceProduct): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'pre_order_starts_at' => ['sometimes', 'nullable', 'date'],
            'pre_order_duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'pre_order_offer_days' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'image' => ['sometimes', 'file', 'image', 'max:5120'],
            'images' => ['sometimes', 'array'],
            'images.*' => ['file', 'image', 'max:5120'],
            'stock' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $images = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images', []) as $file) {
                $path = $file->store('device-products', 'public');
                $images[] = Storage::disk('public')->url($path);
            }
        }
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('device-products', 'public');
            $data['image_url'] = Storage::disk('public')->url($path);
            if (empty($images)) {
                $images[] = $data['image_url'];
            }
        }
        if (!empty($images)) {
            $data['images'] = $images;
            if (empty($data['image_url'])) {
                $data['image_url'] = $images[0];
            }
        }

        $deviceProduct->fill($data)->save();

        return response()->json(['product' => $deviceProduct]);
    }

    public function destroy(DeviceProduct $deviceProduct): JsonResponse
    {
        $deviceProduct->delete();

        return response()->json(['status' => 'ok']);
    }
}
