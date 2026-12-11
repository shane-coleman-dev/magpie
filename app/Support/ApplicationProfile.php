<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Preference;

/**
 * The identity fields application prep may type into a form. What the
 * owner saved wins; anything left blank is read from the resume text
 * (email, phone, LinkedIn, and a name on the first line).
 */
final class ApplicationProfile
{
    public const FIELDS = ['first_name', 'last_name', 'email', 'phone', 'linkedin', 'website', 'location'];

    /**
     * @return array<string, string>
     */
    public static function resolve(Preference $preferences): array
    {
        $saved = is_array($preferences->application_profile) ? $preferences->application_profile : [];
        $profile = self::fromResume((string) $preferences->resume_text);

        foreach (self::FIELDS as $field) {
            $value = trim((string) ($saved[$field] ?? ''));
            if ($value !== '') {
                $profile[$field] = $value;
            }
        }

        $full = trim(($profile['first_name'] ?? '').' '.($profile['last_name'] ?? ''));
        if ($full !== '') {
            $profile['full_name'] = $full;
        }

        return array_filter($profile, fn (string $value) => $value !== '');
    }

    /**
     * Best guesses from the resume text, shown as placeholders in the
     * form and used when the owner leaves a field blank.
     *
     * @return array<string, string>
     */
    public static function fromResume(string $text): array
    {
        $head = mb_substr($text, 0, 1500);
        $found = [];

        if (preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $head, $m)) {
            $found['email'] = $m[0];
        }

        if (preg_match('/(?<!\d)(?:\+?1[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}(?!\d)/', $head, $m)) {
            $found['phone'] = trim($m[0]);
        }

        if (preg_match('#(?:https?://)?(?:www\.)?linkedin\.com/in/[A-Za-z0-9_-]+/?#i', $head, $m)) {
            $found['linkedin'] = str_starts_with(strtolower($m[0]), 'http') ? $m[0] : 'https://'.$m[0];
        }

        foreach (preg_split('/\R/', $head) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // A name line: two to four capitalised words and nothing else.
            if (preg_match('/^([A-Z][a-zA-Z\'-]+)(?:\s+[A-Z]\.?|\s+[A-Z][a-zA-Z\'-]+){0,2}\s+([A-Z][a-zA-Z\'-]+)$/', $line, $m)) {
                $found['first_name'] = $m[1];
                $found['last_name'] = $m[2];
            }
            break;
        }

        return $found;
    }
}
