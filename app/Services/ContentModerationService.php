<?php

declare(strict_types=1);

namespace App\Services;

class ContentModerationService
{
    public const DEFAULT_REJECTION_MESSAGE = 'Your submission appears to contain hate speech, harassment, or offensive language. Please revise it to keep campus feedback respectful.';

    /**
     * Curated English & Filipino/Tagalog hate speech slurs and dehumanizing terms.
     * Matched with word boundaries on normalized text.
     *
     * @var list<string>
     */
    private const HATE_SPEECH_TERMS = [
        // Racial, ethnic, religious, and homophobic/ableist slurs (English)
        'nigger', 'niggers', 'nigga', 'niggas',
        'chink', 'chinks', 'spic', 'spics', 'wetback', 'kike', 'kikes', 'gook',
        'faggot', 'faggots', 'fag', 'fags', 'dyke', 'tranny', 'trannies',
        'retard', 'retards', 'retarded',
        // Severe Filipino/Tagalog dehumanizing & hateful insults
        'salot', 'indio',
    ];

    /**
     * Explicit violence, self-harm, or targeted threat phrases (English & Filipino).
     *
     * @var list<string>
     */
    private const THREAT_PHRASES = [
        // English — death, self-harm, and severe violence threats
        'kill yourself', 'kill yourselves', 'kys', 'go die', 'hope you die', 'wish you were dead',
        'i will kill you', 'ill kill you', 'im going to kill you', 'gonna kill you', 'kill you all',
        'i will hurt you', 'ill hurt you', 'im going to hurt you', 'gonna hurt you',
        'beat you up', 'i will beat you', 'stab you', 'i will stab', 'shoot you', 'i will shoot',
        'shoot up', 'school shooting', 'campus shooting',
        'bomb threat', 'bomb the school', 'bomb the campus', 'plant a bomb', 'blow up the school', 'blow up the campus',
        'burn the school', 'burn the campus', 'burn your house', 'set fire to the campus',
        'rape you', 'i will rape', 'gonna rape', 'assault you',
        'i know where you live', 'we know where you live', 'watch your back', 'hunt you down',
        'find where you live', 'doxx you', 'dox you', 'leak your address', 'ruin your life',
        // Filipino / Tagalog — death, physical assault, weapon, campus, and stalking threats
        'mamatay ka na', 'mamatay kayo', 'mamatay na kayo', 'sana mamatay ka', 'sana mamatay kayo',
        'papatayin kita', 'papatayin ko kayo', 'papatayin ka namin', 'patayin kita', 'patayin ka', 'patayin kayo',
        'magpakamatay ka', 'magpakamatay kayo', 'magbigti ka', 'tumalon ka sa building',
        'sasaksakin kita', 'sasaksakin ko kayo', 'saksakin kita',
        'babarilin kita', 'babarilin ko kayo', 'barilin kita',
        'bubugbugin kita', 'bubugbugin ko kayo', 'bubugbugin ka namin', 'bugbugin kita', 'bugbugin ka',
        'gugulpihin kita', 'gulpihin kita', 'hahambalusin kita',
        'pasasabugin ang campus', 'pasasabugin ang school', 'pasasabugin ko ang', 'may bomba sa campus', 'may bomba sa school',
        'susunugin ang campus', 'susunugin ko ang',
        'gagahasain kita', 'gahasain kita', 'rape in kita',
        'aabangan kita', 'aabangan ka namin', 'abangan kita sa labas', 'abangan ka namin sa labas',
        'alam ko kung saan ka nakatira', 'alam namin kung saan ka nakatira', 'ipapapatay kita', 'ipapabugbog kita',
    ];

    /**
     * Severe English & Filipino/Tagalog profanity and abusive insults.
     *
     * @var list<string>
     */
    private const SEVERE_PROFANITY_TERMS = [
        // English
        'fuck', 'fucker', 'fucking', 'fucked', 'motherfucker', 'motherfucking', 'fuckoff',
        'bitch', 'bitches', 'bitching',
        'shithead', 'bullshit', 'asshole', 'assholes', 'dumbass', 'jackass',
        'cunt', 'cunts', 'whore', 'whores', 'slut', 'sluts', 'bastard', 'bastards',
        // Filipino / Tagalog
        'putangina', 'putang ina', 'putanginamo', 'putang ina mo', 'puta',
        'tangina', 'tanginamo', 'tang ina', 'tang ina mo', 'taena', 'tngina',
        'gago', 'gaga', 'gagu', 'ulol', 'ulul', 'tarantado', 'tarantada',
        'bobo', 'boba', 'tanga', 'inutil', 'hayop ka', 'hayup ka',
        'leche', 'letse', 'peste', 'punyeta', 'pakyu', 'pakyo',
        'kupal', 'hindot', 'kantot', 'kantutan', 'burat', 'titi', 'puke', 'puki', 'pepe mo',
        'jakol', 'salsal', 'pokpok', 'malandi ka', 'walang kwenta kayo', 'bwisit', 'buwisit',
    ];

    /**
     * Inspect text and return the first violation category ('hate_speech', 'threat', 'profanity') or null.
     */
    public function detectViolation(?string $text): ?string
    {
        $raw = trim((string) ($text ?? ''));
        if ($raw === '') {
            return null;
        }

        // Normalize for standard word-boundary checks + collapsed-repeat checks
        $normalized = $this->normalizeText($raw);
        $squashed = $this->collapseRepeatedChars($normalized);

        // Also build a version where single-character spaced/dotted obfuscations like "f u c k" or "g.a.g.o" are joined
        $deobfuscated = $this->joinSplitLetters($normalized);
        $deobfuscatedSquashed = $this->collapseRepeatedChars($deobfuscated);

        $candidates = array_values(array_unique([$normalized, $squashed, $deobfuscated, $deobfuscatedSquashed]));

        foreach ($candidates as $candidate) {
            if ($this->matchesAnyPhrase($candidate, self::THREAT_PHRASES)) {
                return 'threat';
            }
            if ($this->matchesAnyWord($candidate, self::HATE_SPEECH_TERMS)) {
                return 'hate_speech';
            }
            if ($this->matchesAnyWord($candidate, $this->profanityTerms())) {
                return 'profanity';
            }
        }

        // Check masked profanity with explicit asterisk/symbol censoring (e.g. f*ck, sh*t, b*tch, p*tangina, g*go)
        if ($this->matchesMaskedProfanity($raw)) {
            return 'profanity';
        }

        return null;
    }

    /**
     * Validate a map of fieldName => value and return field-keyed validation messages for any violations.
     *
     * @param  array<string, ?string>  $fields
     * @return array<string, string>
     */
    public function validateFields(array $fields): array
    {
        $errors = [];

        foreach ($fields as $field => $value) {
            $violation = $this->detectViolation($value);
            if ($violation !== null) {
                $errors[$field] = match ($violation) {
                    'threat' => 'Your submission contains threatening or harmful language and cannot be sent.',
                    'hate_speech' => 'Your submission contains hate speech or discriminatory language. Please keep feedback respectful.',
                    default => self::DEFAULT_REJECTION_MESSAGE,
                };
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function profanityTerms(): array
    {
        return array_values(array_filter(
            self::SEVERE_PROFANITY_TERMS,
            static fn ($term) => is_string($term) && $term !== ''
        ));
    }

    /**
     * Normalize case, diacritics, and leetspeak while preserving word boundaries.
     */
    private function normalizeText(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        // Replace common leetspeak digits/symbols used to disguise slurs/profanity
        $leetMap = [
            '@' => 'a',
            '4' => 'a',
            '3' => 'e',
            '1' => 'i',
            '!' => 'i',
            '0' => 'o',
            '$' => 's',
            '5' => 's',
            '7' => 't',
            '+' => 't',
        ];
        $text = strtr($text, $leetMap);

        // Replace non-letter separators with spaces so word boundaries remain clean
        $text = (string) preg_replace('/[^a-z\s]+/u', ' ', $text);
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return trim($text);
    }

    /**
     * Collapse 2+ repeated characters down to 1 (e.g. "fuuuuck" -> "fuck", "gaaagooo" -> "gago").
     */
    private function collapseRepeatedChars(string $text): string
    {
        return (string) preg_replace('/([a-z])\1+/u', '$1', $text);
    }

    /**
     * Join runs of 3+ single separated letters (e.g. "f u c k" -> "fuck", "g a g o" -> "gago").
     */
    private function joinSplitLetters(string $text): string
    {
        return (string) preg_replace_callback(
            '/\b(?:[a-z]\s+){2,}[a-z]\b/u',
            static fn (array $m) => str_replace(' ', '', $m[0]),
            $text
        );
    }

    /**
     * Catch asterisk/symbol-masked slurs and profanity (e.g. "f*ck", "b*tch", "g*go", "p*tangina", "sh*t").
     */
    private function matchesMaskedProfanity(string $raw): bool
    {
        $lower = mb_strtolower($raw, 'UTF-8');

        $patterns = [
            '/\bf[\W_]+u[\W_]*c[\W_]*k/u',
            '/\bf[\W_]*[\*\#\@]+[\W_]*c[\W_]*k/u',
            '/\bb[\W_]*[\*\#\@]+[\W_]*t[\W_]*c[\W_]*h/u',
            '/\bs[\W_]*h[\W_]*[\*\#\@]+[\W_]*t\b/u',
            '/\bn[\W_]*[\*\#\@]+[\W_]*g[\W_]*g[\W_]*(?:e[\W_]*r|a)/u',
            '/\bp[\W_]*[\*\#\@]+[\W_]*t[\W_]*a[\W_]*n[\W_]*g[\W_]*i[\W_]*n[\W_]*a/u',
            '/\bt[\W_]*[\*\#\@]+[\W_]*n[\W_]*g[\W_]*i[\W_]*n[\W_]*a/u',
            '/\bg[\W_]*[\*\#\@]+[\W_]*g[\W_]*o\b/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $terms
     */
    private function matchesAnyWord(string $text, array $terms): bool
    {
        foreach ($terms as $term) {
            $pattern = '/\b' . preg_quote($term, '/') . '\b/u';
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $phrases
     */
    private function matchesAnyPhrase(string $text, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            $pattern = '/\b' . preg_quote($phrase, '/') . '\b/u';
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
