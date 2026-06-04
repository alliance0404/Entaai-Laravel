<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GlobalIntegration;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;

class IntegrationCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $items = GlobalIntegration::query()->orderBy('name')->get();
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

    public function collection(string $integration)
    {
        $model = GlobalIntegration::query()->find($integration);
        if (!$model) {
            abort(404);
        }
        if (!Storage::disk('public')->exists($model->collection_path)) {
            abort(404);
        }

        $path = Storage::disk('public')->path($model->collection_path);
        $headers = [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => 'attachment; filename="'.$model->collection_filename.'"',
        ];

        return Response::file($path, $headers);
    }
}
