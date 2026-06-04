<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\GlobalIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminIntegrationCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $items = GlobalIntegration::query()->orderByDesc('id')->get();
        $payload = $items->map(fn (GlobalIntegration $item) => [
            'id' => $item->id,
            'slug' => $item->slug,
            'name' => $item->name,
            'description' => $item->description,
            'collection_filename' => $item->collection_filename,
            'collection_url' => url("/api/integrations/catalog/{$item->id}/collection"),
            'missing_variables' => $item->missing_variables ?? [],
            'updated_at' => $item->updated_at?->toISOString(),
        ]);

        return response()->json($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'collection' => ['required', 'file', 'max:10240'],
        ]);

        $file = $request->file('collection');
        if (!$file instanceof \Illuminate\Http\UploadedFile) {
            return response()->json(['detail' => 'Postman collection is required.'], 422);
        }

        $slug = $this->uniqueSlug($data['name']);
        $missingVariables = $this->extractMissingVariables($file);
        [$storedPath, $originalName] = $this->storeCollection($file, $slug);

        $integration = GlobalIntegration::create([
            'slug' => $slug,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'collection_path' => $storedPath,
            'collection_filename' => $originalName,
            'missing_variables' => $missingVariables,
        ]);

        return response()->json(['integration' => $integration], 201);
    }

    public function update(Request $request, GlobalIntegration $integration): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'collection' => ['nullable', 'file', 'max:10240'],
        ]);

        $integration->name = $data['name'];
        $integration->description = $data['description'] ?? null;

        $file = $request->file('collection');
        if ($file instanceof \Illuminate\Http\UploadedFile) {
            $missingVariables = $this->extractMissingVariables($file);
            if (Storage::disk('public')->exists($integration->collection_path)) {
                Storage::disk('public')->delete($integration->collection_path);
            }
            [$storedPath, $originalName] = $this->storeCollection($file, $integration->slug);
            $integration->collection_path = $storedPath;
            $integration->collection_filename = $originalName;
            $integration->missing_variables = $missingVariables;
        }

        $integration->save();

        return response()->json(['integration' => $integration]);
    }

    public function destroy(string $integration): JsonResponse
    {
        // Do not use implicit route-model binding here.
        // In some deployments the admin UI can fire duplicate deletes (or a delete after refresh),
        // and Laravel would turn "already deleted" into a 404. Deletion should be idempotent.
        $model = GlobalIntegration::query()->find($integration);
        if ($model) {
            if ($model->collection_path && Storage::disk('public')->exists($model->collection_path)) {
                Storage::disk('public')->delete($model->collection_path);
            }
            $model->delete();
        }

        return response()->json(['ok' => true]);
    }

    private function storeCollection(\Illuminate\Http\UploadedFile $file, string $slug): array
    {
        $ext = $file->getClientOriginalExtension();
        $filename = $file->getClientOriginalName() ?: 'collection.json';
        $storedName = 'collection-'.Str::uuid()->toString().($ext ? '.'.$ext : '.json');
        $dir = "integration-catalog/{$slug}";
        Storage::disk('public')->putFileAs($dir, $file, $storedName);

        return ["{$dir}/{$storedName}", $filename];
    }

    private function extractMissingVariables(\Illuminate\Http\UploadedFile $file): array
    {
        $raw = file_get_contents($file->getRealPath());
        if ($raw === false) {
            return [];
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return [];
        }
        $variables = $payload['variable'] ?? [];
        if (!is_array($variables)) {
            return [];
        }
        $missing = [];
        foreach ($variables as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = $item['key'] ?? null;
            $value = $item['value'] ?? null;
            if (is_string($key) && (!is_string($value) || trim($value) === '')) {
                $missing[] = $key;
            }
        }
        return array_values(array_unique($missing));
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base ?: Str::random(8);
        $counter = 2;
        while (GlobalIntegration::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }
        return $slug;
    }
}
