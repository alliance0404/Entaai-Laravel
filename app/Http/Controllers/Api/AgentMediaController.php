<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\CreateAgentVideoJob;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AgentMediaController extends Controller
{
    public function uploadImageAndGenerateVideo(Request $request, Agent $agent): JsonResponse
    {
        $this->assertOwnership($request, $agent);

        $data = $request->validate([
            'image' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'speech_url' => ['nullable', 'url'],
            'speech' => ['nullable', 'file', 'mimetypes:audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/ogg,audio/m4a,audio/x-m4a'],
        ]);

        $upload = $request->file('image');
        $tmpName = 'agent_' . $agent->id . '_' . Str::random(8) . '.' . $upload->getClientOriginalExtension();
        $tmpPath = $upload->storeAs('tmp', $tmpName);
        $absoluteTmp = Storage::path($tmpPath);

        $imageSize = @getimagesize($absoluteTmp);
        if (!$imageSize) {
            Storage::delete($tmpPath);
            return response()->json([
                'detail' => 'Unable to read image dimensions.',
            ], 422);
        }

        [$width, $height] = $imageSize;
        $minSize = 512;
        if ($width < $minSize || $height < $minSize) {
            if (!$this->upscaleImage($absoluteTmp, $minSize)) {
                Storage::delete($tmpPath);
                return response()->json([
                    'detail' => 'Image is too small. Please upload a larger image.',
                    'min_size' => $minSize,
                    'width' => $width,
                    'height' => $height,
                ], 422);
            }

            $imageSize = @getimagesize($absoluteTmp);
            if ($imageSize) {
                [$width, $height] = $imageSize;
            }
        }

        $whiteRatio = $this->whiteRatio($absoluteTmp);
        if ($whiteRatio === null) {
            Storage::delete($tmpPath);
            return response()->json([
                'detail' => 'Unable to analyze image background. Install PHP GD or Python OpenCV.',
            ], 500);
        }
        $WHITE_THRESHOLD = 0.6;
        if ($whiteRatio < $WHITE_THRESHOLD) {
            $replaced = $this->replaceBackgroundWithWhite($absoluteTmp, $upload->getClientOriginalName());
            if ($replaced) {
                $whiteRatio = $this->whiteRatio($absoluteTmp);
            }
            if ($whiteRatio === null) {
                Storage::delete($tmpPath);
                return response()->json([
                    'detail' => 'Unable to analyze image background. Install PHP GD or Python OpenCV.',
                ], 500);
            }
            if ($whiteRatio < $WHITE_THRESHOLD) {
                Storage::delete($tmpPath);
                return response()->json([
                    'detail' => 'Background is not white enough.',
                    'white_ratio' => round($whiteRatio, 3),
                ], 422);
            }
            $imageSize = @getimagesize($absoluteTmp);
            if ($imageSize) {
                [$width, $height] = $imageSize;
            }
        }

        $faceResult = $this->detectFaces($absoluteTmp);
        if (!$faceResult['ok']) {
            Storage::delete($tmpPath);
            Log::error('Face detection failed', [
                'agent_id' => $agent->id,
                'error' => $faceResult['error'] ?? 'unknown',
                'raw' => $faceResult['raw'] ?? null,
            ]);

            return response()->json([
                'detail' => $faceResult['message'] ?? 'Face detection is unavailable.',
            ], 500);
        }

        $faces = (int) ($faceResult['faces'] ?? 0);
        if ($faces < 1) {
            Storage::delete($tmpPath);
            return response()->json([
                'detail' => 'Upload an image with exactly one character on a white background.',
                'faces_detected' => $faces,
            ], 422);
        }
        if ($faces > 1) {
            $faces = 1;
        }

        $fullBody = $this->isFullBodyImage($faceResult, (int) $width, (int) $height);
        if (!empty($faceResult['box'])) {
            $this->cropToFocus($absoluteTmp, $faceResult, $minSize);
        }

        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = mime_content_type($absoluteTmp) ?: $upload->getClientMimeType();
        $ext = $extMap[$mime] ?? strtolower($upload->getClientOriginalExtension());
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }

        $cartoonResult = $this->detectCartoon($absoluteTmp);
        if ($cartoonResult && !empty($cartoonResult['is_cartoon'])) {
            Storage::delete($tmpPath);
            return response()->json([
                'detail' => 'Uploading cartoon characters is not available right now.',
                'reason' => 'cartoon_detected',
                'score' => $cartoonResult['score'] ?? null,
                'metrics' => $cartoonResult['metrics'] ?? null,
            ], 422);
        }

        $avatarPath = "agents/{$agent->id}/avatar.{$ext}";
        Storage::disk('public')->put($avatarPath, file_get_contents($absoluteTmp));
        Storage::delete($tmpPath);

        $speechUrl = $this->resolveSpeechUrl($request, $agent);

        $config = is_array($agent->config) ? $agent->config : [];
        $config['media_full_body'] = $fullBody;
        $agent->config = $config;
        $agent->avatar_path = $avatarPath;
        $agent->video_path = null;
        $agent->video_status = 'queued';
        $agent->video_error = null;
        $agent->vmodel_task_id = null;
        $agent->save();

        CreateAgentVideoJob::dispatch($agent->id, $speechUrl)->onQueue('media');

        return response()->json([
            'status' => $agent->video_status,
            'white_ratio' => round($whiteRatio, 3),
            'faces_detected' => $faces,
            'full_body' => $fullBody,
        ], 202);
    }

    public function mediaStatus(Request $request, Agent $agent): JsonResponse
    {
        $this->assertOwnership($request, $agent);

        $imageUrl = null;
        if ($agent->avatar_path) {
            $imageUrl = url('/api/media/agents/' . $agent->id);
            $avatarPath = Storage::disk('public')->path($agent->avatar_path);
            if (is_file($avatarPath)) {
                $imageUrl .= '?v=' . filemtime($avatarPath);
            }
        }

        $videoUrl = null;
        if ($agent->video_path) {
            $videoUrl = url('/api/media/agents/' . $agent->id . '/video');
            $videoPath = Storage::disk('public')->path($agent->video_path);
            if (is_file($videoPath)) {
                $videoUrl .= '?v=' . filemtime($videoPath);
            }
        }

        return response()->json([
            'status' => $agent->video_status ?? 'idle',
            'image_url' => $imageUrl,
            'video_url' => $videoUrl,
            'task_id' => $agent->vmodel_task_id,
            'error' => $agent->video_error,
            'full_body' => (bool) data_get($agent->config, 'media_full_body', false),
        ]);
    }

    public function serveAgentPortrait(Agent $agent)
    {
        if (!$agent->avatar_path || !Storage::disk('public')->exists($agent->avatar_path)) {
            abort(404);
        }

        $path = Storage::disk('public')->path($agent->avatar_path);
        $mime = mime_content_type($path) ?: 'image/jpeg';
        $size = filesize($path) ?: null;

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=604800',
        ];
        if ($size) {
            $headers['Content-Length'] = $size;
        }

        return Response::file($path, $headers);
    }

    public function serveAgentVideo(Agent $agent)
    {
        if (!$agent->video_path || !Storage::disk('public')->exists($agent->video_path)) {
            abort(404);
        }

        $path = Storage::disk('public')->path($agent->video_path);
        $mime = mime_content_type($path) ?: 'video/mp4';
        $size = filesize($path) ?: null;

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=604800',
        ];

        if ($size) {
            $headers['Content-Length'] = $size;
        }

        return Response::file($path, $headers);
    }

    private function assertOwnership(Request $request, Agent $agent): void
    {
        $userId = $request->user()->id ?? null;
        if (!$agent->device || $agent->device->user_id !== $userId) {
            abort(404);
        }
    }

    private function detectFaces(string $path): array
    {
        $python = '';
        $candidates = [
            '/opt/bitnami/python/bin/python3',
            trim(shell_exec('command -v python3')) ?: '',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate && is_file($candidate) && is_executable($candidate)) {
                if ($this->canImportOpenCv($candidate)) {
                    $python = $candidate;
                    break;
                }
            }
        }
        $script = base_path('scripts/face_detect.py');
        if (!$python || !is_file($script)) {
            return [
                'ok' => false,
                'error' => 'missing_dependency',
                'message' => 'python3 or scripts/face_detect.py is missing. Install Python with OpenCV.',
            ];
        }

        $timeout = trim(shell_exec('command -v timeout')) ? 'timeout 6s ' : '';
        $cmd = sprintf(
            '%s%s %s %s --max-side 640 2>&1',
            $timeout,
            escapeshellcmd($python),
            escapeshellarg($script),
            escapeshellarg($path)
        );

        $raw = shell_exec($cmd) ?? '';
        $data = json_decode($raw, true);

        if (!$data || empty($data['ok'])) {
            $raw = trim($raw);
            $detail = $raw !== '' ? " ({$raw})" : '';

            return [
                'ok' => false,
                'error' => 'detect_failed',
                'message' => 'Face detection failed. Install OpenCV (pip install opencv-python).' . $detail,
                'raw' => $raw,
            ];
        }

        return [
            'ok' => true,
            'faces' => (int) ($data['faces'] ?? 0),
            'box' => $data['box'] ?? null,
            'source' => $data['source'] ?? null,
        ];
    }

    private function detectCartoon(string $path): ?array
    {
        $python = '';
        $candidates = [
            '/opt/bitnami/python/bin/python3',
            trim(shell_exec('command -v python3')) ?: '',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate && is_file($candidate) && is_executable($candidate)) {
                if ($this->canImportOpenCv($candidate)) {
                    $python = $candidate;
                    break;
                }
            }
        }

        $script = base_path('scripts/cartoon_detect.py');
        if (!$python || !is_file($script)) {
            return null;
        }

        $timeout = trim(shell_exec('command -v timeout')) ? 'timeout 6s ' : '';
        $cmd = sprintf(
            '%s%s %s %s 2>&1',
            $timeout,
            escapeshellcmd($python),
            escapeshellarg($script),
            escapeshellarg($path)
        );

        $raw = shell_exec($cmd) ?? '';
        $data = json_decode($raw, true);
        if (!$data || empty($data['ok'])) {
            Log::warning('Cartoon detection failed', ['raw' => trim($raw)]);
            return null;
        }

        return $data;
    }

    private function canImportOpenCv(string $python): bool
    {
        $cmd = sprintf('%s -c %s 2>&1', escapeshellcmd($python), escapeshellarg('import cv2; print("ok")'));
        $out = trim(shell_exec($cmd) ?? '');

        return $out === 'ok';
    }

    private function whiteRatio(string $path): ?float
    {
        $ratio = $this->whiteRatioGd($path);
        if ($ratio !== null) {
            return $ratio;
        }

        return $this->whiteRatioPython($path);
    }

    private function whiteRatioGd(string $path): ?float
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) {
            return null;
        }

        $info = @getimagesize($path);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return null;
        }
        [$width, $height] = [$info[0], $info[1]];

        $binary = @file_get_contents($path);
        if ($binary === false) {
            return null;
        }

        $img = @imagecreatefromstring($binary);
        if (!$img) {
            return null;
        }

        $isWhite = function (int $x, int $y) use ($img): bool {
            $rgb = imagecolorat($img, $x, $y);
            $rgba = imagecolorsforindex($img, $rgb);
            $r = $rgba['red'] ?? 0;
            $g = $rgba['green'] ?? 0;
            $b = $rgba['blue'] ?? 0;
            $a = $rgba['alpha'] ?? 0;
            if ($a >= 100) {
                return true;
            }

            $max = max($r, $g, $b);
            $min = min($r, $g, $b);
            $lum = (0.2126 * $r) + (0.7152 * $g) + (0.0722 * $b);

            return $min >= 215 || ($lum >= 220 && ($max - $min) <= 35);
        };

        // Corner blocks (more tolerant when the character touches edges)
        $cornerSamples = 6;
        $block = (int) max(2, round(min($width, $height) * 0.08));
        $block = (int) min($block, (int) floor(min($width, $height) / 2));
        $stepX = $cornerSamples > 1 ? ($block / ($cornerSamples - 1)) : 0;
        $stepY = $cornerSamples > 1 ? ($block / ($cornerSamples - 1)) : 0;

        $corners = [
            [0, 0],
            [$width - 1 - $block, 0],
            [0, $height - 1 - $block],
            [$width - 1 - $block, $height - 1 - $block],
        ];

        $whiteCorners = 0;
        $totalCorners = 0;
        foreach ($corners as [$x0, $y0]) {
            $x0 = max(0, (int) $x0);
            $y0 = max(0, (int) $y0);
            for ($i = 0; $i < $cornerSamples; $i++) {
                for ($j = 0; $j < $cornerSamples; $j++) {
                    $x = (int) min($width - 1, round($x0 + ($i * $stepX)));
                    $y = (int) min($height - 1, round($y0 + ($j * $stepY)));
                    if ($isWhite($x, $y)) {
                        $whiteCorners++;
                    }
                    $totalCorners++;
                }
            }
        }
        $cornerRatio = $totalCorners > 0 ? ($whiteCorners / $totalCorners) : 0.0;

        // Inner edge frame
        $samplesPerEdge = 24;
        $coords = [];
        $margin = (int) max(2, round(min($width, $height) * 0.03));
        $margin = (int) min($margin, (int) floor(min($width, $height) / 3));
        $innerWidth = max(1, ($width - 1) - ($margin * 2));
        $innerHeight = max(1, ($height - 1) - ($margin * 2));

        for ($i = 0; $i < $samplesPerEdge; $i++) {
            $x = (int) round($margin + ($i * $innerWidth / max($samplesPerEdge - 1, 1)));
            $coords[] = [$x, $margin];
            $coords[] = [$x, $height - 1 - $margin];
        }
        for ($i = 0; $i < $samplesPerEdge; $i++) {
            $y = (int) round($margin + ($i * $innerHeight / max($samplesPerEdge - 1, 1)));
            $coords[] = [$margin, $y];
            $coords[] = [$width - 1 - $margin, $y];
        }

        $unique = [];
        foreach ($coords as [$x, $y]) {
            $unique["{$x},{$y}"] = [$x, $y];
        }

        $whiteEdges = 0;
        $totalEdges = 0;
        foreach ($unique as [$x, $y]) {
            if ($isWhite($x, $y)) {
                $whiteEdges++;
            }
            $totalEdges++;
        }
        $edgeRatio = $totalEdges > 0 ? ($whiteEdges / $totalEdges) : 0.0;

        imagedestroy($img);

        return max($cornerRatio, $edgeRatio);
    }

    private function whiteRatioPython(string $path): ?float
    {
        $python = trim(shell_exec('command -v python3')) ?: '';
        $script = base_path('scripts/white_check.py');
        if (!$python || !is_file($script)) {
            return null;
        }

        $timeout = trim(shell_exec('command -v timeout')) ? 'timeout 6s ' : '';
        $cmd = sprintf(
            '%s%s %s %s 2>&1',
            $timeout,
            escapeshellcmd($python),
            escapeshellarg($script),
            escapeshellarg($path)
        );

        $raw = shell_exec($cmd) ?? '';
        $data = json_decode($raw, true);
        if (!$data || empty($data['ok'])) {
            Log::warning('White background check failed', ['raw' => trim($raw)]);
            return null;
        }

        $ratio = $data['white_ratio'] ?? null;
        if (!is_numeric($ratio)) {
            return null;
        }

        $ratio = (float) $ratio;
        if ($ratio < 0) {
            $ratio = 0.0;
        } elseif ($ratio > 1) {
            $ratio = 1.0;
        }

        return $ratio;
    }

    private function replaceBackgroundWithWhite(string $path, string $filename): bool
    {
        $base = rtrim((string) config('services.ai_builder.url'), '/');
        $fallback = rtrim((string) config('services.ai_builder.fallback_url'), '/');
        $targets = array_values(array_filter([$base, $fallback]));
        if (!$targets) {
            return false;
        }

        foreach ($targets as $target) {
            try {
                $response = Http::timeout(90)
                    ->asMultipart()
                    ->post($target . '/images/white-background', [
                        [
                            'name' => 'image',
                            'contents' => fopen($path, 'r'),
                            'filename' => $filename ?: 'image.png',
                        ],
                    ]);
            } catch (\Throwable $error) {
                Log::warning('AI builder background replace failed.', [
                    'error' => $error->getMessage(),
                    'target' => $target,
                ]);
                continue;
            }

            if (!$response->ok()) {
                Log::warning('AI builder background replace request failed.', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'target' => $target,
                ]);
                continue;
            }

            $payload = $response->json();
            $b64 = $payload['b64'] ?? null;
            if (!$b64 || !is_string($b64)) {
                Log::warning('AI builder background replace returned no image data.', [
                    'target' => $target,
                ]);
                continue;
            }

            $binary = base64_decode($b64, true);
            if ($binary === false) {
                Log::warning('AI builder background replace returned invalid base64.', [
                    'target' => $target,
                ]);
                continue;
            }

            return file_put_contents($path, $binary) !== false;
        }

        return false;
    }

    private function resolveSpeechUrl(Request $request, Agent $agent): ?string
    {
        if ($request->hasFile('speech')) {
            $speech = $request->file('speech');
            $ext = strtolower($speech->getClientOriginalExtension() ?: 'mp3');
            $speechPath = "agents/{$agent->id}/speech.{$ext}";
            Storage::disk('public')->put($speechPath, file_get_contents($speech->getRealPath()));

            return $this->absoluteMediaUrl(Storage::disk('public')->url($speechPath));
        }

        $fallback = $request->input('speech_url')
            ?: config('services.vmodel.default_speech_url')
            ?: 'https://vmodel.ai/data/model/vmodel/talking-photo-turbo/examples_wav_talk_male_law_10s.wav';

        return $fallback ? $this->absoluteMediaUrl($fallback) : null;
    }

    private function absoluteMediaUrl(string $path): ?string
    {
        if (preg_match('~^https?://~i', $path)) {
            return $path;
        }

        $base = $this->mediaBaseUrl();
        if (!$base) {
            return null;
        }

        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    private function mediaBaseUrl(): ?string
    {
        $candidates = [
            config('media.public_base_url'),
            config('app.asset_url'),
            config('app.url'),
            env('APP_URL'),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '') {
                continue;
            }

            if (!preg_match('~^https?://~i', $candidate)) {
                $scheme = str_contains($candidate, 'localhost') || str_contains($candidate, '127.0.0.1')
                    ? 'http://'
                    : 'https://';
                $candidate = $scheme . ltrim($candidate, '/');
            }

            return rtrim($candidate, '/');
        }

        return null;
    }

    private function cropToFocus(string $path, array $faceResult, int $targetSize): bool
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            return false;
        }

        $box = $faceResult['box'] ?? null;
        if (!is_array($box) || count($box) < 4) {
            return false;
        }

        [$x, $y, $w, $h] = array_map('intval', $box);
        if ($w <= 0 || $h <= 0) {
            return false;
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            return false;
        }

        $source = @imagecreatefromstring($data);
        if (!$source) {
            return false;
        }

        $imgW = imagesx($source);
        $imgH = imagesy($source);
        if ($imgW <= 0 || $imgH <= 0) {
            imagedestroy($source);
            return false;
        }

        $x = max(0, min($x, $imgW - 1));
        $y = max(0, min($y, $imgH - 1));
        $w = max(1, min($w, $imgW - $x));
        $h = max(1, min($h, $imgH - $y));

        $boxSize = max($w, $h);
        $sourceType = (string) ($faceResult['source'] ?? 'haar');

        if ($this->isFullBodyImage($faceResult, $imgW, $imgH)) {
            return $this->fitToSquare($path, $targetSize);
        }

        if ($sourceType === 'contour') {
            $desired = (int) ceil(min($imgW, $imgH) * 0.5);
            $cx = $imgW / 2;
            $cy = $imgH * 0.22;
        } else {
            $desired = (int) ceil($boxSize * 2.2);
            $cx = $x + ($w / 2);
            $cy = $y + ($h / 2);
        }

        $desired = max(1, min($desired, min($imgW, $imgH)));
        $left = (int) round($cx - ($desired / 2));
        $top = (int) round($cy - ($desired / 2));
        $left = max(0, min($left, $imgW - $desired));
        $top = max(0, min($top, $imgH - $desired));

        $cropCanvas = imagecreatetruecolor($desired, $desired);
        if (!$cropCanvas) {
            imagedestroy($source);
            return false;
        }

        imagealphablending($cropCanvas, true);
        imagesavealpha($cropCanvas, false);
        $white = imagecolorallocate($cropCanvas, 255, 255, 255);
        imagefilledrectangle($cropCanvas, 0, 0, $desired, $desired, $white);
        imagecopyresampled($cropCanvas, $source, 0, 0, $left, $top, $desired, $desired, $desired, $desired);
        imagedestroy($source);

        $finalCanvas = imagecreatetruecolor($targetSize, $targetSize);
        if (!$finalCanvas) {
            imagedestroy($cropCanvas);
            return false;
        }

        imagealphablending($finalCanvas, true);
        imagesavealpha($finalCanvas, false);
        $white = imagecolorallocate($finalCanvas, 255, 255, 255);
        imagefilledrectangle($finalCanvas, 0, 0, $targetSize, $targetSize, $white);
        imagecopyresampled($finalCanvas, $cropCanvas, 0, 0, 0, 0, $targetSize, $targetSize, $desired, $desired);
        imagedestroy($cropCanvas);

        $mime = mime_content_type($path) ?: 'image/jpeg';
        $ok = false;
        if (str_contains($mime, 'png')) {
            $ok = imagepng($finalCanvas, $path, 6);
        } elseif (str_contains($mime, 'webp') && function_exists('imagewebp')) {
            $ok = imagewebp($finalCanvas, $path, 90);
        } else {
            $ok = imagejpeg($finalCanvas, $path, 92);
        }

        imagedestroy($finalCanvas);

        return (bool) $ok;
    }

    private function isFullBodyImage(array $faceResult, int $imgW, int $imgH): bool
    {
        $box = $faceResult['box'] ?? null;
        if (!is_array($box) || count($box) < 4) {
            return false;
        }
        [$x, $y, $w, $h] = array_map('intval', $box);
        if ($w <= 0 || $h <= 0 || $imgW <= 0 || $imgH <= 0) {
            return false;
        }
        $faceAreaRatio = ($w * $h) / ($imgW * $imgH);
        $faceHeightRatio = $h / $imgH;
        $faceWidthRatio = $w / $imgW;
        $portraitRatio = $imgH / max(1, $imgW);
        $faceTopRatio = $y / max(1, $imgH);
        return $faceAreaRatio < 0.28
            || $faceHeightRatio < 0.42
            || $faceWidthRatio < 0.42
            || ($portraitRatio > 1.2 && $faceTopRatio < 0.25 && $faceHeightRatio < 0.6);
    }

    private function fitToSquare(string $path, int $targetSize): bool
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            return false;
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            return false;
        }

        $source = @imagecreatefromstring($data);
        if (!$source) {
            return false;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($source);
            return false;
        }

        $scale = min($targetSize / $width, $targetSize / $height);
        $newWidth = (int) max(1, round($width * $scale));
        $newHeight = (int) max(1, round($height * $scale));
        $offsetX = (int) round(($targetSize - $newWidth) / 2);
        $offsetY = (int) round(($targetSize - $newHeight) / 2);

        $canvas = imagecreatetruecolor($targetSize, $targetSize);
        if (!$canvas) {
            imagedestroy($source);
            return false;
        }

        imagealphablending($canvas, true);
        imagesavealpha($canvas, false);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $targetSize, $targetSize, $white);

        imagecopyresampled(
            $canvas,
            $source,
            $offsetX,
            $offsetY,
            0,
            0,
            $newWidth,
            $newHeight,
            $width,
            $height
        );
        imagedestroy($source);

        $mime = mime_content_type($path) ?: 'image/jpeg';
        $ok = false;
        if (str_contains($mime, 'png')) {
            $ok = imagepng($canvas, $path, 6);
        } elseif (str_contains($mime, 'webp') && function_exists('imagewebp')) {
            $ok = imagewebp($canvas, $path, 90);
        } else {
            $ok = imagejpeg($canvas, $path, 92);
        }

        imagedestroy($canvas);

        return (bool) $ok;
    }

    private function upscaleImage(string $path, int $minSize): bool
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            return false;
        }

        $data = @file_get_contents($path);
        if ($data === false) {
            return false;
        }

        $source = @imagecreatefromstring($data);
        if (!$source) {
            return false;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width <= 0 || $height <= 0) {
            imagedestroy($source);
            return false;
        }

        $scale = max($minSize / $width, $minSize / $height);
        $newWidth = (int) ceil($width * $scale);
        $newHeight = (int) ceil($height * $scale);

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if (!$canvas) {
            imagedestroy($source);
            return false;
        }

        imagealphablending($canvas, true);
        imagesavealpha($canvas, false);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($source);

        $mime = mime_content_type($path) ?: 'image/jpeg';
        $ok = false;
        if (str_contains($mime, 'png')) {
            $ok = imagepng($canvas, $path, 6);
        } elseif (str_contains($mime, 'webp') && function_exists('imagewebp')) {
            $ok = imagewebp($canvas, $path, 90);
        } else {
            $ok = imagejpeg($canvas, $path, 92);
        }

        imagedestroy($canvas);

        return (bool) $ok;
    }
}
