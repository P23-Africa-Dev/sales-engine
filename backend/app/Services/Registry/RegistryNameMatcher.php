<?php

namespace App\Services\Registry;

use Illuminate\Support\Str;

/**
 * Registers list thousands of similar names ("ACME LTD", "ACME HOLDINGS LTD", "ACME
 * SERVICES LTD"); taking the wrong one gives the wrong directors. A register entry
 * counts only when its name is the company's name once legal forms are set aside.
 */
class RegistryNameMatcher
{
    private const LEGAL_FORMS = [
        'limited', 'ltd', 'plc', 'llp', 'lp', 'inc', 'llc', 'corp', 'corporation', 'co', 'company',
        'sa', 'sas', 'sasu', 'sarl', 'eurl', 'sca', 'snc', 'gmbh', 'ag', 'kg', 'bv', 'nv', 'pty', 'pvt',
        'the',
    ];

    public function normalize(string $name): string
    {
        // Registers often drop accents ("LUMIERE" for "Lumière").
        $name = mb_strtolower(Str::ascii(trim($name)));
        $name = str_replace(['&', '+'], ' and ', $name);
        $name = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
        $words = array_filter(
            explode(' ', $name),
            fn (string $word): bool => $word !== '' && ! in_array($word, self::LEGAL_FORMS, true),
        );

        return implode(' ', $words);
    }

    public function same(string $registered, string $wanted): bool
    {
        $a = $this->normalize($registered);
        $b = $this->normalize($wanted);

        return $a !== '' && $a === $b;
    }

    /**
     * "SURNAME, Forename Middle" (UK register style) or "SURNAME" + "Forenames" → "Forename Surname".
     * Only the first forename is kept: it is how people sign emails and profiles.
     */
    public function personName(string $surname, string $forenames = ''): string
    {
        if ($forenames === '' && str_contains($surname, ',')) {
            [$surname, $forenames] = array_map('trim', explode(',', $surname, 2));
        }
        $forenames = trim((string) preg_replace('/^(?:mr|mrs|ms|miss|dr|sir|dame|lord|lady|prof)\.?\s+/iu', '', $forenames));
        $first = (string) (preg_split('/[\s,]+/u', $forenames)[0] ?? '');
        if ($first === '' || trim($surname) === '') {
            return '';
        }

        $full = trim($first.' '.$surname);

        return mb_convert_case(mb_strtolower((string) preg_replace('/\s+/u', ' ', $full)), MB_CASE_TITLE);
    }
}
