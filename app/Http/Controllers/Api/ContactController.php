<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ContactController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'plan' => ['nullable', 'string', 'max:255'],
        ]);

        $toAddress = (string) config('mail.from.address');
        if ($toAddress === '') {
            return response()->json([
                'detail' => 'Contact destination email is not configured.',
            ], 500);
        }

        $fromName = (string) (config('mail.from.name') ?: config('app.name') ?: 'Website');
        $subject = trim((string) $data['subject']);

        $body = implode("\n", [
            'New contact form submission',
            'Name: ' . trim((string) $data['name']),
            'Email: ' . trim((string) $data['email']),
            'Plan: ' . trim((string) ($data['plan'] ?? '')), 
            '',
            'Message:',
            (string) $data['message'],
        ]);

        try {
            Mail::raw($body, static function ($message) use ($toAddress, $fromName, $data, $subject): void {
                $message->to($toAddress)
                    ->subject('[Contact] ' . $subject)
                    ->replyTo((string) $data['email'], (string) $data['name']);

                if ($toAddress !== '') {
                    $message->from($toAddress, $fromName);
                }
            });
        } catch (\Throwable $exception) {
            Log::error('contact_form_send_failed', [
                'email' => (string) $data['email'],
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'detail' => 'Unable to send your message right now. Please try again later.',
            ], 500);
        }

        return response()->json(['status' => 'ok']);
    }
}
