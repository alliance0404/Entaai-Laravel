<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ChatAttachmentController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'integer'],
            'files' => ['required'],
            'files.*' => [
                'file',
                'max:10240',
                'mimetypes:image/jpeg,image/png,image/webp,image/gif,application/pdf,text/plain,text/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ],
        ]);

        $device = $request->user()->devices()->whereKey($data['device_id'])->firstOrFail();
        $files = $request->file('files', []);
        if ($files instanceof \Illuminate\Http\UploadedFile) {
            $files = [$files];
        }

        $stored = [];
        foreach ($files as $file) {
            if (!$file instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }
            $ext = $file->getClientOriginalExtension();
            $storedName = Str::uuid()->toString().($ext ? '.'.$ext : '');
            $path = "chat-attachments/{$device->id}/{$storedName}";
            Storage::disk('public')->putFileAs("chat-attachments/{$device->id}", $file, $storedName);
            $url = $this->absoluteMediaUrl(Storage::disk('public')->url($path));
            $stored[] = [
                'name' => $file->getClientOriginalName(),
                'stored_name' => $storedName,
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'url' => $url,
            ];
        }

        return response()->json(['attachments' => $stored]);
    }

    private function absoluteMediaUrl(string $path): string
    {
        $path = trim($path);
        if (preg_match('~^https?://~i', $path)) {
            // return preg_replace('/^http:\\/\\//i', 'https://', $path);
            return $path;
        }

        $base = rtrim((string) config('media.public_base_url', config('app.url')), '/');
        if (!str_starts_with($base, 'https://')) {
            $base = preg_replace('/^http:\\/\\//i', 'https://', $base);
        }
        $path = '/'.ltrim($path, '/');
        return $base.$path;
    }
}
