<?php

namespace App\Services\Registry;

use App\Models\ApiUsage;
use App\Models\Organization;
use App\Services\Registry\Contracts\CompanyRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * UK Companies House public data API: free, needs a key (HTTP basic auth, key as the
 * user name), 600 requests per 5 minutes per key.
 */
class CompaniesHouseRegistry implements CompanyRegistry
{
    /** Officer roles that are people running the company (corporate officers and secretaries are not). */
    private const ROLES = [
        'director' => 'Director',
        'llp-designated-member' => 'Designated Member',
        'llp-member' => 'Member',
        'general-partner-in-a-limited-partnership' => 'General Partner',
    ];

    /** Up to this many directors, they are the people running the company. */
    private const SMALL_BOARD = 3;

    public function __construct(private readonly RegistryNameMatcher $names) {}

    public function label(): string
    {
        return 'Companies House';
    }

    public function countries(): array
    {
        return ['GB'];
    }

    public function isPaid(): bool
    {
        return false;
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.companies_house.api_key')) !== '';
    }

    public function lookup(Organization $organization, string $companyName, ?string $location = null): ?array
    {
        $search = $this->get($organization, '/search/companies', ['q' => $companyName, 'items_per_page' => 10], 'search');
        $match = collect($search['items'] ?? [])
            ->first(fn ($item): bool => is_array($item)
                && ($item['company_status'] ?? '') === 'active'
                && $this->names->same((string) ($item['title'] ?? ''), $companyName));
        if (! is_array($match) || trim((string) ($match['company_number'] ?? '')) === '') {
            return null;
        }

        $number = (string) $match['company_number'];
        $officers = $this->get($organization, '/company/'.rawurlencode($number).'/officers', ['items_per_page' => 50], 'officers');

        $people = [];
        foreach ($officers['items'] ?? [] as $officer) {
            if (! is_array($officer) || ! empty($officer['resigned_on'])) {
                continue;
            }
            $role = self::ROLES[(string) ($officer['officer_role'] ?? '')] ?? null;
            $name = $this->names->personName((string) ($officer['name'] ?? ''));
            if ($role === null || $name === '') {
                continue;
            }
            $described = $this->roleWithOccupation($role, (string) ($officer['occupation'] ?? ''));
            $people[] = ['name' => $name, 'role' => $described, 'plain' => $described === $role];
        }

        // In a small company the directors run it. On a larger board with no stated
        // occupations (Tesco lists 11 "director"s) the register can't say who the chief
        // executive is: those names are board members, a last resort after the company's
        // own leadership page and the web search.
        $unclear = count($people) > self::SMALL_BOARD
            && ! collect($people)->contains(fn (array $p): bool => ! $p['plain']);
        $people = array_map(fn (array $p): array => [
            'name' => $p['name'],
            'role' => $unclear && $p['plain'] ? 'Board member' : $p['role'],
        ], $people);

        return [
            'company' => (string) $match['title'],
            'url' => 'https://find-and-update.company-information.service.gov.uk/company/'.rawurlencode($number).'/officers',
            'officers' => $people,
        ];
    }

    /**
     * Every UK board member is registered as "Director"; the occupation they declare is what
     * tells the chief executive from a non-executive. Generic occupations add nothing.
     */
    private function roleWithOccupation(string $role, string $occupation): string
    {
        $occupation = trim(mb_convert_case(mb_strtolower($occupation), MB_CASE_TITLE));
        if ($occupation === '' || preg_match('/^(?:company )?director$|^none$|^n\/a$|^retired$/i', $occupation)) {
            return $role;
        }

        return $role.' · '.mb_substr($occupation, 0, 60);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(Organization $organization, string $path, array $query, string $endpoint): array
    {
        try {
            $response = Http::timeout(15)
                ->withBasicAuth((string) config('services.companies_house.api_key'), '')
                ->acceptJson()
                ->get(rtrim((string) config('services.companies_house.base_url'), '/').$path, $query);
        } catch (\Throwable $e) {
            Log::info('Companies House request failed', ['error' => $e->getMessage()]);

            return [];
        }

        ApiUsage::query()->create([
            'organization_id' => $organization->id,
            'provider' => 'companies_house',
            'endpoint' => $endpoint,
            'units' => 1,
            'estimated_cost' => 0,
            'meta' => ['status' => $response->status()],
        ]);

        if (! $response->successful()) {
            // 429 (rate limit) or 404: no answer this time, never an error for the user.
            Log::info('Companies House returned an error', ['status' => $response->status(), 'endpoint' => $endpoint]);

            return [];
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
