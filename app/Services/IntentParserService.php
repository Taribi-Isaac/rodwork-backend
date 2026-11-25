<?php

namespace App\Services;

use App\Models\ServiceCategory;

/**
 * Deterministic (rules-based) voice transcript → structured discovery query.
 * Supports Nigerian Pidgin fillers and relative GPS phrases ("around me").
 * City coordinates come from the client city_lookup map (ARCH-D07 bridge).
 */
class IntentParserService
{
    /** @var list<string> */
    private const FILLER_WORDS = [
        'abeg', 'please', 'find', 'me', 'a', 'an', 'i', 'need',
        'want', 'looking', 'for', 'wetin', 'dey', 'na', 'my',
        'is', 'and', 'the', 'some', 'someone', 'person',
    ];

    /** @var list<string> Longest-first relative GPS phrases. */
    private const RELATIVE_LOCATION_TRIGGERS = [
        'around here',
        'around me',
        'near me',
        'nearby',
        'closest',
        'nearest',
        'here',
    ];

    /**
     * @param  array<string, array{lat?: mixed, lng?: mixed, display_name?: mixed, displayName?: mixed}>  $cityLookup
     * @return array{
     *   parsed_query: string,
     *   parsed_lat: float,
     *   parsed_lng: float,
     *   parsed_area_label: string,
     *   service_category_id: int|null,
     *   use_gps: bool
     * }
     */
    public function parse(
        string $transcript,
        float $fallbackLat,
        float $fallbackLng,
        array $cityLookup,
        ?string $fallbackAreaLabel = null,
    ): array {
        $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $transcript) ?? $transcript));

        [$text, $useGps] = $this->extractRelativeLocation($normalized);

        if ($useGps) {
            $lat = $fallbackLat;
            $lng = $fallbackLng;
            $areaLabel = $fallbackAreaLabel !== null && $fallbackAreaLabel !== ''
                ? $fallbackAreaLabel
                : 'your current location';
            $remaining = $text;
        } else {
            [$remaining, $lat, $lng, $areaLabel] = $this->extractCityLocation(
                $text,
                $cityLookup,
                $fallbackLat,
                $fallbackLng,
                $fallbackAreaLabel,
            );
        }

        // Match categories/synonyms on text that still includes multi-word phrases
        // (e.g. "sink is leaking") before filler stripping.
        $match = $this->matchCategoryOrSynonym($remaining);
        if ($match !== null) {
            $parsedQuery = $match['name'];
            $categoryId = $match['id'];
        } else {
            $stripped = $this->stripFillers($remaining);
            $parsedQuery = $stripped !== '' ? $stripped : $remaining;
            $categoryId = null;
        }

        return [
            'parsed_query' => $parsedQuery,
            'parsed_lat' => $lat,
            'parsed_lng' => $lng,
            'parsed_area_label' => $areaLabel,
            'service_category_id' => $categoryId,
            'use_gps' => $useGps,
        ];
    }

    /**
     * @return array{0: string, 1: bool} remaining text, use_gps
     */
    private function extractRelativeLocation(string $normalized): array
    {
        foreach (self::RELATIVE_LOCATION_TRIGGERS as $trigger) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($trigger, '/').'(?![\p{L}\p{N}])/u';
            if (! preg_match($pattern, $normalized)) {
                continue;
            }
            $remaining = trim(preg_replace($pattern, ' ', $normalized) ?? $normalized);
            $remaining = trim(preg_replace('/\s+/u', ' ', $remaining) ?? $remaining);

            return [$remaining, true];
        }

        return [$normalized, false];
    }

    /**
     * @param  array<string, array{lat?: mixed, lng?: mixed, display_name?: mixed, displayName?: mixed}>  $cityLookup
     * @return array{0: string, 1: float, 2: float, 3: string}
     */
    private function extractCityLocation(
        string $normalized,
        array $cityLookup,
        float $fallbackLat,
        float $fallbackLng,
        ?string $fallbackAreaLabel,
    ): array {
        $keys = array_keys($cityLookup);
        usort($keys, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($keys as $key) {
            $variants = array_values(array_unique(array_filter([
                mb_strtolower(trim((string) $key)),
                mb_strtolower(trim(str_replace(['-', '_'], ' ', (string) $key))),
            ])));

            foreach ($variants as $needle) {
                if ($needle === '') {
                    continue;
                }
                $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($needle, '/').'(?![\p{L}\p{N}])/u';
                if (! preg_match($pattern, $normalized)) {
                    continue;
                }

                $entry = $cityLookup[$key];
                $lat = isset($entry['lat']) ? (float) $entry['lat'] : $fallbackLat;
                $lng = isset($entry['lng']) ? (float) $entry['lng'] : $fallbackLng;
                $label = $entry['display_name']
                    ?? $entry['displayName']
                    ?? ucwords(str_replace(['-', '_'], ' ', (string) $key));

                $remaining = trim(preg_replace($pattern, ' ', $normalized) ?? $normalized);
                $remaining = trim(preg_replace('/\s+/u', ' ', $remaining) ?? $remaining);
                $remaining = trim(preg_replace('/\bin\s*$/u', '', $remaining) ?? $remaining);

                return [$remaining, $lat, $lng, (string) $label];
            }
        }

        return [
            $normalized,
            $fallbackLat,
            $fallbackLng,
            $fallbackAreaLabel !== null && $fallbackAreaLabel !== ''
                ? $fallbackAreaLabel
                : 'your current location',
        ];
    }

    /**
     * Prefer longest synonym/name match contained in the transcript.
     *
     * @return array{id: int, name: string}|null
     */
    private function matchCategoryOrSynonym(string $remaining): ?array
    {
        if ($remaining === '') {
            return null;
        }

        $categories = ServiceCategory::query()
            ->where('is_active', true)
            ->with('synonyms')
            ->get();

        $candidates = [];
        foreach ($categories as $category) {
            $candidates[] = [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'term' => mb_strtolower((string) $category->name),
            ];
            foreach ($category->synonyms as $synonym) {
                $candidates[] = [
                    'id' => (int) $category->id,
                    'name' => (string) $category->name,
                    'term' => mb_strtolower(trim((string) $synonym->term)),
                ];
            }
        }

        usort($candidates, fn (array $a, array $b) => mb_strlen($b['term']) <=> mb_strlen($a['term']));

        foreach ($candidates as $candidate) {
            $term = $candidate['term'];
            if ($term === '') {
                continue;
            }
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $remaining)) {
                return [
                    'id' => $candidate['id'],
                    'name' => $candidate['name'],
                ];
            }
        }

        return null;
    }

    private function stripFillers(string $text): string
    {
        $words = preg_split('/\s+/u', $text) ?: [];
        $kept = [];
        foreach ($words as $word) {
            $clean = mb_strtolower(trim($word, " \t\n\r\0\x0B.,!?;:'\""));
            if ($clean === '' || in_array($clean, self::FILLER_WORDS, true)) {
                continue;
            }
            $kept[] = $word;
        }

        return trim(implode(' ', $kept));
    }
}
