<?php

namespace App\Services\Discovery\Adapters;

use App\Models\ApiUsage;
use App\Services\Discovery\Contracts\DiscoverySourceInterface;
use App\Services\Discovery\DiscoveryGeo;
use App\Services\Discovery\DiscoveryProviderHealth;
use App\Services\Discovery\DTO\IcpBrief;
use App\Services\Discovery\DTO\RawDiscoveryHit;
use App\Services\Discovery\DTO\SearchContext;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Serper Places (Google Maps listings) for company discovery. Each listing is a real,
 * located business with its own website and main phone line — strong territory evidence
 * and a contact number before any enrichment runs. Company searches only.
 */
class SerperPlacesDiscoveryAdapter implements DiscoverySourceInterface
{
    public const PROVIDER = 'serper_places';

    /** Territories queried per call; the orchestrator already splits multi-country plans by region. */
    private const MAX_TERRITORIES = 2;

    /** A full Places page; a shorter first page means there is no second page worth paying for. */
    private const FULL_PAGE = 8;

    public function __construct(
        private readonly DiscoveryGeo $geo,
        private readonly ?DiscoveryProviderHealth $health = null,
    ) {}

    public function key(): string
    {
        return self::PROVIDER;
    }

    public function isEnabled(): bool
    {
        return trim((string) config('services.serper.api_key')) !== ''
            && (bool) config('services.serper.places_enabled', true);
    }

    public function search(IcpBrief $brief, SearchContext $ctx): Collection
    {
        if (! $this->isEnabled() || $brief->isPeopleSearch() || $brief->isAuthoritativePeopleQuery()) {
            return collect();
        }

        $theme = $this->theme($brief);
        if ($theme === '') {
            return collect();
        }

        $plan = $this->queryPlan($brief, $theme);
        $maxPages = max(1, min(3, (int) config('services.serper.places_pages', 2)));

        $hits = collect();
        $pending = array_map(static fn (array $entry): array => $entry + ['page' => 1], $plan);
        while ($pending !== []) {
            $results = $this->fetch($pending, $ctx);
            $next = [];
            foreach ($pending as $index => $entry) {
                $places = $results[$index] ?? [];
                foreach ($places as $place) {
                    $hit = $this->mapPlace(is_array($place) ? $place : []);
                    if ($hit !== null) {
                        $hits->push($hit);
                    }
                }
                // Only pay for the next page when this one came back full.
                if (count($places) >= self::FULL_PAGE && $entry['page'] < $maxPages) {
                    $next[] = ['page' => $entry['page'] + 1] + $entry;
                }
            }
            $pending = $next;
        }

        // A business found by several city searches, or a chain's branches, is one company lead.
        return $hits->unique(fn (RawDiscoveryHit $hit): string => mb_strtolower($hit->name))->values();
    }

    /**
     * Where to look: a territory that names a city is searched as written; a country is
     * searched in its main business cities (Maps ranks around one centre otherwise);
     * anything outside the catalog falls back to the territory as typed.
     *
     * @return list<array{q: string, gl?: string, hl?: string}>
     */
    public function queryPlan(IcpBrief $brief, string $theme): array
    {
        $territories = array_slice(array_values(array_filter(
            array_map(static fn ($t): string => is_string($t) ? trim($t) : '', $brief->territories),
        )), 0, self::MAX_TERRITORIES);
        if ($territories === []) {
            return [['q' => $theme]];
        }

        $citiesPerCountry = max(1, min(5, (int) config('services.serper.places_cities', 3)));
        $plan = [];
        foreach ($territories as $territory) {
            $region = $this->geo->regionFromValue($territory);
            if ($region === null) {
                $plan[] = ['q' => $theme.' in '.$territory];

                continue;
            }

            $locale = ['gl' => $region['gl'], 'hl' => $this->geo->searchLanguage($region['gl'])];
            $namedCity = $this->geo->cityInValue($territory, $region);
            $cities = $namedCity !== null ? [] : array_slice(array_values($region['cities']), 0, $citiesPerCountry);

            if ($namedCity !== null || $cities === []) {
                $plan[] = ['q' => $theme.' in '.$territory] + $locale;

                continue;
            }
            foreach ($cities as $city) {
                $plan[] = ['q' => $theme.' in '.$city.', '.$region['label']] + $locale;
            }
        }

        return array_values(array_map(
            'unserialize',
            array_unique(array_map('serialize', $plan)),
        ));
    }

    /**
     * @param  array<int, array{q: string, gl?: string, hl?: string, page: int}>  $entries
     * @return array<int, list<mixed>>
     */
    private function fetch(array $entries, SearchContext $ctx): array
    {
        $baseUrl = rtrim((string) config('services.serper.base_url'), '/');
        $responses = Http::pool(function ($pool) use ($entries, $baseUrl) {
            foreach ($entries as $index => $entry) {
                $pool->as((string) $index)
                    ->timeout(20)
                    ->withHeaders([
                        'X-API-KEY' => (string) config('services.serper.api_key'),
                        'Content-Type' => 'application/json',
                    ])
                    ->post($baseUrl.'/places', array_filter([
                        'q' => $entry['q'],
                        'gl' => $entry['gl'] ?? null,
                        'hl' => $entry['hl'] ?? null,
                        'page' => $entry['page'] > 1 ? $entry['page'] : null,
                    ]));
            }
        });

        $results = [];
        foreach ($entries as $index => $entry) {
            $response = $responses[(string) $index] ?? null;
            if (! $response instanceof Response) {
                continue;
            }

            $this->logUsage($ctx, $entry['q'], $response->status());
            if (! $response->successful()) {
                $this->health?->recordFailure(self::PROVIDER, $response->status(), $response->body());
                Log::info('Serper places search failed', ['status' => $response->status()]);

                continue;
            }

            $places = $response->json('places');
            $results[$index] = is_array($places) ? array_values($places) : [];
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $place
     */
    public function mapPlace(array $place): ?RawDiscoveryHit
    {
        $name = trim((string) ($place['title'] ?? ''));
        if ($name === '') {
            return null;
        }

        $website = $this->ownWebsite(trim((string) ($place['website'] ?? '')));
        $address = trim((string) ($place['address'] ?? ''));
        $category = trim((string) ($place['category'] ?? ''));
        $phone = trim((string) ($place['phoneNumber'] ?? $place['phone'] ?? ''));
        $rating = $place['rating'] ?? null;

        $snippet = implode(' · ', array_filter([
            $category,
            $address,
            is_numeric($rating) ? $rating.'★ ('.(int) ($place['ratingCount'] ?? 0).' reviews)' : null,
        ]));

        return new RawDiscoveryHit(
            name: $name,
            source: 'web',
            provider: self::PROVIDER,
            website: $website !== '' ? $website : null,
            location: $address !== '' ? $address : null,
            sector: $category !== '' ? $category : null,
            snippet: $snippet !== '' ? $snippet : null,
            url: $website !== '' ? $website : null,
            externalId: isset($place['cid']) ? (string) $place['cid'] : null,
            meta: array_filter([
                'phone' => $phone,
                'address' => $address,
                'category' => $category,
                'rating' => $rating,
            ], static fn ($v): bool => $v !== null && $v !== ''),
        );
    }

    /**
     * Maps often gives a Google redirect ("google.com/goto?url=…") instead of the business's
     * own site. That is not their website: treat it as unknown so contact lookups never
     * crawl Google, and the lead is kept on its phone line.
     */
    private function ownWebsite(string $website): string
    {
        if ($website === '') {
            return '';
        }
        $host = mb_strtolower((string) (parse_url($website, PHP_URL_HOST) ?? ''));

        return $host === '' || preg_match('/(^|\.)google\.[a-z.]+$/', $host) === 1 ? '' : $website;
    }

    private function theme(IcpBrief $brief): string
    {
        $theme = $brief->cleanedUserQuery();
        if ($theme === '') {
            $theme = $brief->industries !== [] ? (string) $brief->industries[0] : $brief->interestSearchSeed();
        }
        // Maps search wants a short business-type phrase, not a sentence.
        $theme = preg_replace('/\b(in|across|within|based in)\s+[\p{L}\s,]+$/u', '', $theme) ?? $theme;
        $words = preg_split('/\s+/u', trim($theme)) ?: [];

        return trim(implode(' ', array_slice($words, 0, 6)));
    }

    private function logUsage(SearchContext $ctx, string $query, int $status): void
    {
        try {
            ApiUsage::query()->create([
                'organization_id' => $ctx->organizationId,
                'provider' => 'serper',
                'endpoint' => 'places',
                'units' => 1,
                'estimated_cost' => 0.005,
                'meta' => ['status' => $status, 'query' => $query],
            ]);
        } catch (\Throwable) {
            // Usage logging must never fail a discovery run.
        }
    }
}
