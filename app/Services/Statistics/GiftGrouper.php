<?php

namespace App\Services\Statistics;

use App\Services\GiftKeywordMatcher;
use Illuminate\Support\Str;

/**
 * Groups free gift texts by similarity: « Vélo 24" », « un vélo » and « velos » are one group.
 *
 * The group of a gift is its first meaningful word, without article, size, accent, case nor plural.
 * Words too general to say what the gift is (kit, jeu, carte...) are completed with the next one.
 * Groups whose words are almost the same (typing errors) are then merged.
 * A gift text naming several gifts is counted once, in the group of the first one.
 */
class GiftGrouper
{
    /** Minimum similarity of two words, in percent, to consider one as a typing error of the other */
    private const WORD_SIMILARITY = 85;

    /** Shorter words are never merged: one letter changes their meaning */
    private const MIN_FUZZY_LENGTH = 5;

    /** Ignored words, without accent */
    private const STOP_WORDS = [
        'un', 'une', 'des', 'de', 'du', 'le', 'la', 'les', 'au', 'aux', 'en', 'et', 'ou', 'avec', 'pour', 'par', 'sur',
        'tout', 'tous', 'toute', 'toutes', 'ce', 'que', 'qui', 'vous', 'son', 'sa', 'ses', 'mon', 'ma', 'mes',
        'avoir', 'oui', 'non', 'tres', 'plus', 'petit', 'petite', 'petits', 'petites', 'grand', 'grande', 'grands',
        'grandes', 'gros', 'grosse', 'grosses', 'beau', 'belle', 'joli', 'jolie', 'nouveau', 'nouvelle', 'super',
        'taille', 'pointure', 'cm', 'enfant', 'enfants', 'bebe', 'bebes', 'ado', 'ados', 'fille', 'filles', 'garcon',
        'garcons', 'an', 'ans', 'mois',
    ];

    /** General words, without accent nor plural, completed with the next word */
    private const GENERAL_WORDS = [
        'accessoire', 'appareil', 'article', 'bon', 'boite', 'cadeau', 'carte', 'coffret', 'ensemble', 'jeu', 'jouet',
        'kit', 'machine', 'materiel', 'objet', 'paire', 'produit', 'set', 'table', 'tapis',
    ];

    /**
     * @param  array<string, int>  $gifts  gift text => number of children
     * @return array<string, array{label: string, gifts: array<int, string>}> most requested group first;
     *                                                                        texts without any meaningful word are left out
     */
    public function group(array $gifts): array
    {
        $candidates = [];

        foreach ($gifts as $gift => $count) {
            $gift = (string) $gift; // PHP turns a numeric key into an integer
            $words = $this->groupWords($gift);

            if ($words === []) {
                continue;
            }

            $key = implode(' ', array_keys($words));
            $candidates[$key]['count'] = ($candidates[$key]['count'] ?? 0) + $count;
            $candidates[$key]['gifts'][$gift] = $count;

            $spelling = implode(' ', $words);
            $candidates[$key]['spellings'][$spelling] = ($candidates[$key]['spellings'][$spelling] ?? 0) + $count;
        }

        // Most requested first (then by name, for a stable result): a typing error joins the usual spelling
        uksort($candidates, fn (string|int $a, string|int $b): int => $candidates[$b]['count'] <=> $candidates[$a]['count']
            ?: strcmp((string) $a, (string) $b));

        $groups = [];

        foreach ($candidates as $key => $candidate) {
            $key = (string) $key;
            $similarKey = $this->similarKey($key, array_keys($groups));

            if ($similarKey === null) {
                $groups[$key] = ['label' => $this->label($key, $candidate), 'gifts' => $candidate['gifts']];
            } else {
                $groups[$similarKey]['gifts'] += $candidate['gifts'];
            }
        }

        return array_map(function (array $group): array {
            arsort($group['gifts']);

            return ['label' => $group['label'], 'gifts' => array_map(strval(...), array_keys($group['gifts']))];
        }, $groups);
    }

    /**
     * Words naming the group of a gift: normalized word => original word.
     *
     * @return array<string, string>
     */
    private function groupWords(string $gift): array
    {
        $words = [];

        foreach (preg_split('/[^\p{L}\p{M}\p{N}-]+/u', $gift, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = trim($word, '-');
            $normalized = str_replace('-', '', GiftKeywordMatcher::normalize($word));

            // Single letters (l', d'), sizes (24, 10x10, 3d) and empty words
            if (strlen($normalized) < 2 || ctype_digit($normalized[0]) || in_array($normalized, self::STOP_WORDS, true)) {
                continue;
            }

            $singular = $this->singular($normalized);
            $words[$singular] = mb_strtolower($word);

            if (! in_array($singular, self::GENERAL_WORDS, true) || count($words) === 2) {
                break;
            }
        }

        return $words;
    }

    private function singular(string $word): string
    {
        return strlen($word) > 3 ? preg_replace('/[sx]$/', '', $word) : $word;
    }

    /**
     * @param  array<int, string|int>  $keys
     */
    private function similarKey(string $key, array $keys): ?string
    {
        foreach ($keys as $existing) {
            if ($this->areSimilar($key, (string) $existing)) {
                return (string) $existing;
            }
        }

        return null;
    }

    private function areSimilar(string $a, string $b): bool
    {
        $wordsA = explode(' ', $a);
        $wordsB = explode(' ', $b);

        if (count($wordsA) !== count($wordsB)) {
            return false;
        }

        // Word by word: « kit de couture » and « kit de peinture » only look alike because of « kit »
        foreach ($wordsA as $index => $word) {
            if (! $this->areSimilarWords($word, $wordsB[$index])) {
                return false;
            }
        }

        return true;
    }

    private function areSimilarWords(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        if ($a[0] !== $b[0] || min(strlen($a), strlen($b)) < self::MIN_FUZZY_LENGTH) {
            return false;
        }

        similar_text($a, $b, $percent);

        return $percent >= self::WORD_SIMILARITY;
    }

    /**
     * Most frequent (then shortest) gift text for a group of two words (« Kit de géologie » reads better than
     * « kit géologie ») or when most children of the group use it (« Pâte à modeler »), otherwise the usual
     * spelling of the word.
     *
     * @param  array{count: int, gifts: array<string, int>, spellings: array<string, int>}  $candidate
     */
    private function label(string $key, array $candidate): string
    {
        $useGiftText = str_contains($key, ' ') || max($candidate['gifts']) > $candidate['count'] / 2;
        $texts = $useGiftText ? $candidate['gifts'] : $candidate['spellings'];

        uksort($texts, fn (string|int $a, string|int $b): int => $texts[$b] <=> $texts[$a]
            ?: mb_strlen((string) $a) <=> mb_strlen((string) $b)
            ?: strcmp((string) $a, (string) $b));

        return Str::ucfirst(trim((string) array_key_first($texts)));
    }
}
