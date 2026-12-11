<?php

declare(strict_types=1);

namespace App\Intake;

/**
 * Plain text from a posting's HTML description (sometimes entity-encoded
 * twice, as Greenhouse sends it), keeping paragraph breaks so the first
 * line of a Hacker News post stays its own line.
 */
final class StubText
{
    /**
     * A trimmed string, or null when the value isn't one or is blank.
     */
    public static function clean(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public static function fromHtml(mixed $html): ?string
    {
        if (! is_string($html) || trim($html) === '') {
            return null;
        }

        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = (string) preg_replace('#<(br|/p|p|/div|/li|li|/h\d|h\d)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\n\s*/', "\n", $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * A salary line the salary parser can read, when the source gives
     * numbers but the description doesn't mention them.
     */
    public static function salaryLine(mixed $min, mixed $max, mixed $currency, mixed $period): ?string
    {
        $min = is_numeric($min) ? (int) $min : null;
        $max = is_numeric($max) ? (int) $max : null;

        if ($min === null && $max === null) {
            return null;
        }

        $range = $min !== null && $max !== null && $max !== $min
            ? number_format($min).' - '.number_format($max)
            : number_format((int) ($min ?? $max));

        $currency = is_string($currency) && $currency !== '' ? strtoupper($currency).' ' : '';
        $period = is_string($period) && $period !== '' ? ' per '.strtolower(preg_replace('/ly$/i', '', $period) ?? $period) : '';

        return "Salary: {$currency}{$range}{$period}";
    }

    public static function join(?string ...$parts): ?string
    {
        $parts = array_values(array_filter($parts, fn (?string $part) => $part !== null && trim($part) !== ''));

        return $parts === [] ? null : implode("\n\n", $parts);
    }
}
