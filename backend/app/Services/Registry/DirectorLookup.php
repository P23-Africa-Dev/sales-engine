<?php

namespace App\Services\Registry;

use App\Models\Organization;
use App\Services\Discovery\DiscoveryGeo;
use App\Services\Enrichment\WebsiteContactCrawler;
use App\Services\Registry\Contracts\CompanyRegistry;
use Illuminate\Support\Facades\Cache;

/**
 * Who runs this company, in any country. Levels, by the company's country:
 *  1. a free official register (Companies House, France…),
 *  2. a paid data partner where one is connected,
 *  3. the company's own leadership / team pages (any country with a website).
 * The web-search lookup in LeadProfileEnrichmentService is the last resort after these.
 *
 * A person is returned only with a role a source states for them at this company.
 *
 * @phpstan-type Director array{name: string, title: string, source: string, source_url: string, level: string}
 */
class DirectorLookup
{
    private const CACHE_DAYS = 30;

    /** Roles an ICP names when it wants whoever runs the company (not a functional director). */
    private const TOP_ROLE = '/\b(?:ceo|chief executive|managing director|md|founder|co-founder|owner|president|chair(?:man|woman|person)?|general manager|country manager|managing partner|g[ée]rant|pr[ée]sident|directeur g[ée]n[ée]ral|directrice g[ée]n[ée]rale|gesch[äa]ftsf[üu]hrer(?:in)?|director general|diretor geral|amministratore delegato|executive)\b/iu';

    /** Titles of people who run the company, including registered board directors, in our search languages. */
    private const LEADER_ROLE = '/\b(?:ceo|chief executive|managing director|md|founder|co-founder|owner|president|chair(?:man|woman|person)?|director|general manager|country manager|managing partner|principal|g[ée]rant|pr[ée]sident|directeur g[ée]n[ée]ral|directrice g[ée]n[ée]rale|gesch[äa]ftsf[üu]hrer(?:in)?|vorstand|bestuurder|directeur|director general|diretor geral|amministratore delegato)\b/iu';

    /**
     * @param  list<CompanyRegistry>  $registries
     */
    public function __construct(
        private readonly array $registries,
        private readonly DiscoveryGeo $geo,
        private readonly WebsiteContactCrawler $crawler,
    ) {}

    /**
     * ISO country of the company: from its own location when known, else the first ICP territory.
     *
     * @param  list<string>  $territories
     */
    public function countryFor(?string $location, array $territories = []): ?string
    {
        foreach (array_merge([(string) $location], $territories) as $value) {
            $region = trim((string) $value) !== '' ? $this->geo->regionFromValue((string) $value) : null;
            if ($region !== null) {
                return strtoupper($region['hunterCountry']);
            }
        }

        return null;
    }

    /** How the local press and profiles write "the person who runs the company". */
    private const LOCAL_LEADER_TITLES = [
        'de' => 'Geschäftsführer', 'fr' => 'directeur général', 'nl' => 'algemeen directeur', 'es' => 'director general',
        'pt' => 'diretor geral', 'it' => 'amministratore delegato', 'sv' => 'VD', 'da' => 'administrerende direktør',
        'no' => 'daglig leder', 'pl' => 'prezes zarządu', 'tr' => 'genel müdür',
    ];

    /**
     * Serper country and language for a company in this ISO country, so the search reads
     * local results in the local language.
     *
     * @return array{gl?: string, hl?: string}
     */
    public function searchLocale(?string $country): array
    {
        if ($country === null) {
            return [];
        }
        foreach ($this->geo->regions() as $region) {
            if (strtoupper($region['hunterCountry']) === strtoupper($country)) {
                return ['gl' => $region['gl'], 'hl' => $this->geo->searchLanguage($region['gl'])];
            }
        }

        return [];
    }

    /** The local-language title for the company's leader, when the country doesn't search in English. */
    public function localLeaderTitle(?string $country): ?string
    {
        $language = $this->searchLocale($country)['hl'] ?? 'en';

        return self::LOCAL_LEADER_TITLES[$language] ?? null;
    }

    /**
     * @param  list<string>  $wantedRoles
     */
    public function wantsTopLeaders(array $wantedRoles): bool
    {
        foreach ($wantedRoles as $wanted) {
            if (preg_match(self::TOP_ROLE, mb_strtolower((string) $wanted))) {
                return true;
            }
        }

        return $wantedRoles === [];
    }

    /**
     * @param  list<string>  $wantedRoles  The ICP's decision makers.
     * @param  bool  $strict  Only someone whose role matches a wanted role (or a leadership role when
     *                        the ICP asks for leaders). Non-strict also accepts any registered officer
     *                        or named team member: used only after the web search found no one.
     * @return Director|null
     */
    public function find(Organization $organization, string $companyName, ?string $country, array $wantedRoles, ?string $website = null, bool $strict = true, ?string $location = null): ?array
    {
        $companyName = trim($companyName);
        if ($companyName === '') {
            return null;
        }

        foreach ($this->candidates($organization, $companyName, $country, $website, $location) as $candidate) {
            // A non-executive is never "the CEO the ICP asked for", only a last resort.
            if (! $strict || ($this->rank($candidate['title']) < 3 && $this->roleFits($candidate['title'], $wantedRoles))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Every named person a source states a role for, best source first: free register, paid
     * register, company website. Cached per company and country.
     *
     * @return list<Director>
     */
    public function candidates(Organization $organization, string $companyName, ?string $country, ?string $website, ?string $location = null): array
    {
        $key = 'director-lookup:v2:'.md5(mb_strtolower($companyName).'|'.$country.'|'.mb_strtolower((string) $website).'|'.mb_strtolower((string) $location));

        return Cache::remember($key, now()->addDays(self::CACHE_DAYS), function () use ($organization, $companyName, $country, $website, $location): array {
            $people = [];
            foreach ($this->registriesFor($country) as $registry) {
                $record = $registry->lookup($organization, $companyName, $location);
                foreach ($record['officers'] ?? [] as $officer) {
                    $people[] = [
                        'name' => $officer['name'],
                        'title' => $officer['role'],
                        'source' => $registry->label(),
                        'source_url' => (string) ($record['url'] ?? ''),
                        'level' => $registry->isPaid() ? 'data_partner' : 'official_registry',
                    ];
                }
                if ($people !== []) {
                    break;
                }
            }

            foreach ($this->websitePeople($website) as $person) {
                $people[] = $person;
            }

            return $this->leadersFirst($people);
        });
    }

    /**
     * @return list<CompanyRegistry>
     */
    private function registriesFor(?string $country): array
    {
        if ($country === null) {
            return [];
        }

        $matching = array_values(array_filter(
            $this->registries,
            fn (CompanyRegistry $registry): bool => $registry->isConfigured() && in_array($country, $registry->countries(), true),
        ));
        usort($matching, fn (CompanyRegistry $a, CompanyRegistry $b): int => $a->isPaid() <=> $b->isPaid());

        return $matching;
    }

    /**
     * People the company's own leadership / team pages name with a title.
     *
     * @return list<Director>
     */
    private function websitePeople(?string $website): array
    {
        $website = trim((string) $website);
        if ($website === '') {
            return [];
        }

        try {
            $crawl = $this->crawler->crawl($website);
        } catch (\Throwable) {
            return [];
        }

        $people = [];
        foreach ($crawl['people'] ?? [] as $person) {
            $title = trim((string) ($person['title'] ?? ''));
            $name = trim((string) ($person['name'] ?? ''));
            if ($name === '' || $title === '') {
                continue;
            }
            $people[] = [
                'name' => $name,
                'title' => mb_substr($title, 0, 90),
                'source' => 'Company website',
                'source_url' => (string) ($person['source_url'] ?? ''),
                'level' => 'company_website',
            ];
        }

        return $people;
    }

    /**
     * @param  list<Director>  $people
     * @return list<Director>
     */
    private function leadersFirst(array $people): array
    {
        $seen = [];
        $unique = [];
        foreach ($people as $person) {
            $key = mb_strtolower($person['name']);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $person;
            }
        }

        // Whoever runs the company first, then deputies and other leaders, then everyone else;
        // stable within each rank so the source order (register before website) holds.
        $ranked = array_map(fn (array $p, int $i): array => [$this->rank($p['title']), $i, $p], $unique, array_keys($unique));
        usort($ranked, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(fn (array $row): array => $row[2], $ranked);
    }

    /**
     * @param  list<string>  $wantedRoles
     */
    public function roleFits(string $title, array $wantedRoles): bool
    {
        $title = mb_strtolower($title);
        $wantsLeaders = $wantedRoles === [];
        foreach ($wantedRoles as $wanted) {
            $wanted = mb_strtolower(trim($wanted));
            if ($wanted === '') {
                continue;
            }
            if (preg_match(self::TOP_ROLE, $wanted)) {
                $wantsLeaders = true;
            }
            // Same function words: "Head of Sales" fits "Sales Director", not "Finance Director".
            $significant = array_diff(
                preg_split('/[^\p{L}]+/u', $wanted) ?: [],
                ['', 'of', 'and', 'the', 'head', 'director', 'manager', 'chief', 'officer', 'vp', 'vice', 'president', 'lead', 'senior'],
            );
            foreach ($significant as $word) {
                if (mb_strlen($word) >= 3 && str_contains($title, $word)) {
                    return true;
                }
            }
        }

        return $wantsLeaders && $this->isLeader($title);
    }

    private function rank(string $title): int
    {
        $title = mb_strtolower($title);
        // Non-executives and independents sit on the board but don't run the company.
        if (preg_match('/non[- ]?exec|independent|nominee|secretary/u', $title)) {
            return 3;
        }
        if (preg_match(self::TOP_ROLE, $title) && ! preg_match('/\b(?:d[ée]l[ée]gu[ée]e?|deputy|adjoint|assistant|vice|stellvertret\w*|conseil|board|supervisory|aufsichtsrat\w*)\b/u', $title)) {
            return 0;
        }

        return $this->isLeader($title) ? 1 : 2;
    }

    private function isLeader(string $title): bool
    {
        return preg_match(self::LEADER_ROLE, $title) === 1;
    }
}
