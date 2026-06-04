<?php

namespace App\Services\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class TelegramApiService
{
    public function getMe(string $token): Response
    {
        return Http::get($this->baseUrl($token).'/getMe');
    }

    public function setWebhook(string $token, string $url, ?string $secret = null): Response
    {
        $payload = ['url' => $url];
        if ($secret) {
            $payload['secret_token'] = $secret;
        }

        return Http::asForm()->post($this->baseUrl($token).'/setWebhook', $payload);
    }

    public function sendMessage(string $token, array $payload): Response
    {
        return Http::asForm()->post($this->baseUrl($token).'/sendMessage', $payload);
    }

    public function getFile(string $token, string $fileId): Response
    {
        return Http::asForm()->post($this->baseUrl($token).'/getFile', [
            'file_id' => $fileId,
        ]);
    }

    public function fileUrl(string $token, string $filePath): string
    {
        return 'https://api.telegram.org/file/bot'.$token.'/'.ltrim($filePath, '/');
    }

    private function baseUrl(string $token): string
    {
        return 'https://api.telegram.org/bot'.$token;
    }
}
