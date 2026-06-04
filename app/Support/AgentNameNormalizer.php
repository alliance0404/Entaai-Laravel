<?php

namespace App\Support;

final class AgentNameNormalizer
{
    /**
     * Normalize agent names for stable DB storage + filesystem paths.
     *
     * Primary goal: avoid Arabic letter variants causing two different names
     * (e.g., "موسي" vs "موسى") which break agent file lookups.
     */
    public static function normalize(string $value): string
    {
        $name = trim($value);
        if ($name === '') {
            return '';
        }

        // Remove tatweel + Arabic diacritics.
        $name = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $name) ?? $name;

        // Normalize common variants.
        $map = [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ى' => 'ي', // crucial for موسى vs موسي
            'ؤ' => 'و',
            'ئ' => 'ي',
        ];
        $name = strtr($name, $map);

        // Collapse whitespace.
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        return trim($name);
    }
}

