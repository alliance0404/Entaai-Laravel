<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\KioskRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AdminKioskReleaseController extends Controller
{
    private const CHUNK_UPLOAD_DIR = 'kiosk-release-uploads';

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package' => ['nullable', 'string', 'max:255'],
            'channel' => ['nullable', 'string', 'max:64'],
        ]);

        $query = KioskRelease::query()->latest('id');
        if (!empty($data['package'])) {
            $query->where('package', (string) $data['package']);
        }
        if (!empty($data['channel'])) {
            $query->where('channel', (string) $data['channel']);
        }

        return response()->json(
            $query
                ->limit(25)
                ->get()
                ->map(fn (KioskRelease $r) => [
                    'id' => $r->id,
                    'package' => $r->package,
                    'channel' => $r->channel,
                    'versionCode' => (int) $r->version_code,
                    'versionName' => $r->version_name,
                    'apkUrl' => $this->absolutePublicUrl((string) $r->apk_relative_path, (int) $r->version_code),
                    'sha256' => $r->sha256,
                    'created_at' => optional($r->created_at)?->toISOString(),
                ])
                ->values()
        );
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'package' => ['required', 'string', 'max:255'],
                'channel' => ['nullable', 'string', 'max:64'],
                'version_code' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
                'version_name' => ['nullable', 'string', 'max:64'],
                'apk' => ['required', 'file', 'mimes:apk', 'max:1024000'],
            ]);

            $package = trim((string) $data['package']);
            $channel = trim((string) ($data['channel'] ?? 'stable'));
            [$nextCode, $nextName] = $this->resolveNextVersion(
                $package,
                $channel,
                isset($data['version_code']) ? (int) $data['version_code'] : null,
                (string) ($data['version_name'] ?? '')
            );

            $uploaded = $request->file('apk');
            $release = $this->storeReleaseFromPath(
                $uploaded->getRealPath(),
                $package,
                $channel,
                $nextCode,
                $nextName,
                (int) ($request->user()?->id ?? 0)
            );

            return response()->json([
                'id' => $release->id,
                'package' => $release->package,
                'channel' => $release->channel,
                'versionCode' => (int) $release->version_code,
                'versionName' => $release->version_name,
                'apkUrl' => $this->absolutePublicUrl((string) $release->apk_relative_path, (int) $release->version_code),
                'sha256' => $release->sha256,
            ], 201);
        } catch (Throwable $e) {
            report($e);
            return response()->json([
                'message' => 'APK upload failed.',
                'detail' => app()->hasDebugModeEnabled() ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(Request $request, KioskRelease $release): JsonResponse
    {
        $data = $request->validate([
            'version_code' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'version_name' => ['nullable', 'string', 'max:64'],
        ]);

        $hasVersionCode = array_key_exists('version_code', $data);
        $hasVersionName = array_key_exists('version_name', $data);
        if (!$hasVersionCode && !$hasVersionName) {
            return response()->json(['message' => 'Nothing to update.'], 422);
        }

        if ($hasVersionCode) {
            $release->version_code = (int) $data['version_code'];
        }
        if ($hasVersionName) {
            $release->version_name = trim((string) $data['version_name']);
        }
        $release->save();

        return response()->json([
            'id' => $release->id,
            'package' => $release->package,
            'channel' => $release->channel,
            'versionCode' => (int) $release->version_code,
            'versionName' => $release->version_name,
            'apkUrl' => $this->absolutePublicUrl((string) $release->apk_relative_path, (int) $release->version_code),
            'sha256' => $release->sha256,
            'created_at' => optional($release->created_at)?->toISOString(),
        ]);
    }

    public function initChunkedUpload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package' => ['required', 'string', 'max:255'],
            'channel' => ['nullable', 'string', 'max:64'],
            'version_code' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'version_name' => ['nullable', 'string', 'max:64'],
            'filename' => ['nullable', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1', 'max:1073741824'],
            'total_chunks' => ['required', 'integer', 'min:1', 'max:5000'],
            'chunk_size' => ['nullable', 'integer', 'min:65536', 'max:8388608'],
        ]);

        $uploadId = (string) Str::uuid();
        $chunkSize = (int) ($data['chunk_size'] ?? 2 * 1024 * 1024);
        $meta = [
            'id' => $uploadId,
            'package' => trim((string) $data['package']),
            'channel' => trim((string) ($data['channel'] ?? 'stable')),
            'version_code' => isset($data['version_code']) ? (int) $data['version_code'] : null,
            'version_name' => trim((string) ($data['version_name'] ?? '')),
            'filename' => trim((string) ($data['filename'] ?? 'app-release.apk')),
            'size' => (int) $data['size'],
            'total_chunks' => (int) $data['total_chunks'],
            'chunk_size' => $chunkSize,
            'created_by' => (int) ($request->user()?->id ?? 0),
        ];

        $baseDir = $this->chunkUploadBaseDir($uploadId);
        Storage::disk('local')->makeDirectory($baseDir . '/chunks');
        Storage::disk('local')->put($baseDir . '/meta.json', json_encode($meta, JSON_UNESCAPED_UNICODE));

        return response()->json([
            'upload_id' => $uploadId,
            'chunk_size' => $chunkSize,
            'total_chunks' => (int) $meta['total_chunks'],
        ]);
    }

    public function uploadChunk(Request $request, string $uploadId): JsonResponse
    {
        $meta = $this->loadChunkMeta($uploadId);
        if ($meta === null) {
            return response()->json(['message' => 'Upload session not found.'], 404);
        }

        $data = $request->validate([
            'index' => ['required', 'integer', 'min:0'],
            'chunk' => ['required', 'file', 'max:8192'],
        ]);

        $index = (int) $data['index'];
        if ($index >= (int) ($meta['total_chunks'] ?? 0)) {
            return response()->json(['message' => 'Chunk index out of range.'], 422);
        }

        $chunk = $request->file('chunk');
        $chunkPath = $this->chunkUploadBaseDir($uploadId) . '/chunks/' . $this->chunkName($index);
        Storage::disk('local')->putFileAs(dirname($chunkPath), $chunk, basename($chunkPath));

        return response()->json(['ok' => true, 'index' => $index]);
    }

    public function completeChunkedUpload(Request $request, string $uploadId): JsonResponse
    {
        $meta = $this->loadChunkMeta($uploadId);
        if ($meta === null) {
            return response()->json(['message' => 'Upload session not found.'], 404);
        }

        $totalChunks = (int) ($meta['total_chunks'] ?? 0);
        if ($totalChunks < 1) {
            return response()->json(['message' => 'Invalid upload metadata.'], 422);
        }

        $baseDir = $this->chunkUploadBaseDir($uploadId);
        $assembledRelative = $baseDir . '/assembled.apk';
        $assembledAbs = Storage::disk('local')->path($assembledRelative);
        @mkdir(dirname($assembledAbs), 0775, true);
        $out = fopen($assembledAbs, 'wb');
        if (!$out) {
            return response()->json(['message' => 'Failed to initialize APK assembly.'], 500);
        }

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $partRel = $baseDir . '/chunks/' . $this->chunkName($i);
                if (!Storage::disk('local')->exists($partRel)) {
                    fclose($out);
                    @unlink($assembledAbs);
                    return response()->json(['message' => "Missing chunk {$i}."], 422);
                }
                $partAbs = Storage::disk('local')->path($partRel);
                $in = fopen($partAbs, 'rb');
                if (!$in) {
                    fclose($out);
                    @unlink($assembledAbs);
                    return response()->json(['message' => "Failed to read chunk {$i}."], 500);
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
            }
            fclose($out);

            [$nextCode, $nextName] = $this->resolveNextVersion(
                (string) ($meta['package'] ?? ''),
                (string) ($meta['channel'] ?? 'stable'),
                isset($meta['version_code']) ? (int) $meta['version_code'] : null,
                (string) ($meta['version_name'] ?? '')
            );

            $release = $this->storeReleaseFromPath(
                $assembledAbs,
                (string) ($meta['package'] ?? ''),
                (string) ($meta['channel'] ?? 'stable'),
                $nextCode,
                $nextName,
                (int) ($meta['created_by'] ?? 0)
            );

            Storage::disk('local')->deleteDirectory($baseDir);

            return response()->json([
                'id' => $release->id,
                'package' => $release->package,
                'channel' => $release->channel,
                'versionCode' => (int) $release->version_code,
                'versionName' => $release->version_name,
                'apkUrl' => $this->absolutePublicUrl((string) $release->apk_relative_path, (int) $release->version_code),
                'sha256' => $release->sha256,
            ], 201);
        } catch (Throwable $e) {
            fclose($out);
            @unlink($assembledAbs);
            report($e);
            return response()->json([
                'message' => 'APK upload finalization failed.',
                'detail' => app()->hasDebugModeEnabled() ? $e->getMessage() : null,
            ], 500);
        }
    }

    private function bumpVersionName(string $base): string
    {
        $value = trim($base);
        if ($value === '') {
            return '1.0.1';
        }

        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $value, $m)) {
            return '1.0.1';
        }

        $major = (int) $m[1];
        $minor = (int) $m[2];
        $patch = (int) $m[3];

        return sprintf('%d.%d.%d', $major, $minor, $patch + 1);
    }

    private function resolveNextVersion(
        string $package,
        string $channel,
        ?int $requestedVersionCode,
        string $requestedVersionName
    ): array
    {
        $latest = KioskRelease::query()
            ->where('package', $package)
            ->where('channel', $channel)
            ->orderByDesc('version_code')
            ->first();

        $previousCode = (int) ($latest?->version_code ?? 1);
        $nextCode = ($requestedVersionCode !== null && $requestedVersionCode > 0)
            ? $requestedVersionCode
            : ($previousCode + 1);
        $nextName = trim($requestedVersionName);
        if ($nextName === '') {
            $nextName = $this->bumpVersionName($latest?->version_name ?? '1.0.0');
        }

        return [$nextCode, $nextName];
    }

    private function storeReleaseFromPath(
        string $sourcePath,
        string $package,
        string $channel,
        int $versionCode,
        string $versionName,
        int $createdBy
    ): KioskRelease {
        $safePackage = preg_replace('/[^A-Za-z0-9._-]+/', '_', $package) ?: 'kiosk';
        $safeChannel = preg_replace('/[^A-Za-z0-9._-]+/', '_', $channel) ?: 'stable';
        $filename = "{$safePackage}_{$safeChannel}.apk";

        $targetRelative = 'releases/' . $filename;
        $read = fopen($sourcePath, 'rb');
        if (!$read) {
            throw new \RuntimeException('Unable to read source APK file.');
        }
        Storage::disk('public')->put($targetRelative, $read);
        fclose($read);

        $fullPath = Storage::disk('public')->path($targetRelative);
        $sha256 = hash_file('sha256', $fullPath) ?: '';
        $size = @filesize($fullPath) ?: null;

        $relativePath = 'storage/' . ltrim($targetRelative, '/');

        $existing = KioskRelease::query()
            ->where('package', $package)
            ->where('channel', $channel)
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            $existing->version_code = $versionCode;
            $existing->version_name = $versionName;
            $existing->apk_filename = $filename;
            $existing->apk_relative_path = $relativePath;
            $existing->sha256 = strtolower($sha256);
            $existing->file_size = $size;
            $existing->created_by = $createdBy > 0 ? $createdBy : null;
            $existing->save();
            $release = $existing;
        } else {
            $release = KioskRelease::query()->create([
                'package' => $package,
                'channel' => $channel,
                'version_code' => $versionCode,
                'version_name' => $versionName,
                'apk_filename' => $filename,
                'apk_relative_path' => $relativePath,
                'sha256' => strtolower($sha256),
                'file_size' => $size,
                'created_by' => $createdBy > 0 ? $createdBy : null,
            ]);
        }

        KioskRelease::query()
            ->where('package', $package)
            ->where('channel', $channel)
            ->where('id', '!=', $release->id)
            ->delete();

        return $release;
    }

    private function chunkUploadBaseDir(string $uploadId): string
    {
        return self::CHUNK_UPLOAD_DIR . '/' . $uploadId;
    }

    private function chunkName(int $index): string
    {
        return sprintf('%06d.part', $index);
    }

    private function loadChunkMeta(string $uploadId): ?array
    {
        $path = $this->chunkUploadBaseDir($uploadId) . '/meta.json';
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }
        $raw = (string) Storage::disk('local')->get($path);
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function absolutePublicUrl(string $relativePath, int $versionCode = 0): string
    {
        $url = url('/' . ltrim($relativePath, '/'));
        $base = preg_replace('/^http:\/\//i', 'https://', $url) ?: $url;
        if ($versionCode > 0) {
            return $base . '?v=' . $versionCode;
        }
        return $base;
    }
}
