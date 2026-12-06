<?php

namespace App\Services;

class ContentModerationService
{
    private const RESERVED_USERNAMES = [
        'admin', 'administrator', 'root', 'support', 'soporte',
        'aura', 'aurafox', 'moderator', 'moderador', 'staff', 'system',
    ];

    // Lista base extensible para cumplir politicas UGC de App Store y Google Play
    private const BLOCKED_TERMS = [
        'puto', 'puta', 'pendejo', 'pendeja', 'verga', 'chingar', 'cabron',
        'maricon', 'joto', 'nazi', 'hitler', 'porn', 'xxx', 'onlyfans', 'sexo',
    ];

    public function isAllowedUsername(string $username): bool
    {
        $lower = mb_strtolower($username);
        if (in_array($lower, self::RESERVED_USERNAMES, true)) {
            return false;
        }
        return ! $this->containsProhibitedLanguage($lower);
    }

    public function containsProhibitedLanguage(string $text): bool
    {
        $normalized = mb_strtolower($text);
        foreach (self::BLOCKED_TERMS as $term) {
            if (preg_match('/\b' . preg_quote($term, '/') . '\b/u', $normalized)) {
                return true;
            }
        }
        return false;
    }
}
