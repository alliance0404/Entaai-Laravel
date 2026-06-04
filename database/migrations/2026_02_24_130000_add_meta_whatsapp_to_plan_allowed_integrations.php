<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('plans')->select('id', 'allowed_integrations')->get();
        foreach ($rows as $row) {
            $current = $this->decodeArray($row->allowed_integrations);
            if (count($current) === 0) {
                continue;
            }
            if (!in_array('meta-whatsapp', $current, true)) {
                $current[] = 'meta-whatsapp';
            }
            DB::table('plans')
                ->where('id', $row->id)
                ->update(['allowed_integrations' => json_encode(array_values(array_unique($current)))]);
        }
    }

    public function down(): void
    {
        $rows = DB::table('plans')->select('id', 'allowed_integrations')->get();
        foreach ($rows as $row) {
            $current = $this->decodeArray($row->allowed_integrations);
            if (count($current) === 0) {
                continue;
            }
            $next = array_values(array_filter($current, static fn ($id) => $id !== 'meta-whatsapp'));
            DB::table('plans')
                ->where('id', $row->id)
                ->update(['allowed_integrations' => json_encode($next)]);
        }
    }

    private function decodeArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(
                static fn ($id) => is_string($id) ? trim($id) : '',
                $value
            )));
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter(array_map(
            static fn ($id) => is_string($id) ? trim($id) : '',
            $decoded
        )));
    }
};
