<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AgentBrandController extends Controller
{
    public function store(Request $request, Agent $agent): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'logo' => [
                'required',
                'file',
                'max:5120',
                'mimetypes:image/jpeg,image/png,image/webp,image/gif,image/svg+xml',
            ],
        ]);

        $device = $request->user()->devices()->whereKey($data['device_id'])->firstOrFail();
        if ($agent->device_id !== $device->id) {
            abort(404);
        }

        $file = $request->file('logo');
        if (!$file instanceof \Illuminate\Http\UploadedFile) {
            return response()->json(['detail' => 'Logo file is required.'], 422);
        }

        $ext = $file->getClientOriginalExtension();
        $storedName = 'brand-logo-'.Str::uuid()->toString().($ext ? '.'.$ext : '');
        $dir = "agents/{$agent->id}/brand";
        Storage::disk('public')->putFileAs($dir, $file, $storedName);

        $path = "{$dir}/{$storedName}";
        $url = $this->absoluteMediaUrl(Storage::disk('public')->url($path));

        $config = is_array($agent->config) ? $agent->config : [];
        $brand = $config['brand_profile'] ?? [];
        if (!is_array($brand)) {
            $brand = [];
        }
        $brand['logo_url'] = $url;
        $config['brand_profile'] = $brand;

        $agent->update(['config' => $config]);

        return response()->json([
            'logo_url' => $url,
            'brand_profile' => $brand,
        ]);
    }

    private function absoluteMediaUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }
        $base = rtrim((string) config('media.public_base_url', config('app.url')), '/');
        $path = '/'.ltrim($path, '/');
        return $base.$path;
    }
}
