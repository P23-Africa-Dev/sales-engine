<?php

namespace App\Services\Research;

use App\Models\ApiUsage;
use App\Models\Organization;
use App\Services\Intent\SocialPostDateParser;
use App\Services\Llm\GlmClient;
use App\Services\Registry\DirectorLookup;
use App\Services\Registry\RegistryNameMatcher;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * "What happened at this company in the last 30 days", for a lead or opportunity:
 * up to three dated points, each tied to a source the searches returned. Runs on
 * demand (when someone opens the record) and is cached for a week.
 *
 * @phpstan-type ActivityPoint array{date: ?string, text: string, source: string, url: string}
 * @phpstan-type ActivityBrief array{status: string, points: list<ActivityPoint>, generated_at: string}
 */
class RecentActivityBrief
{
    public const FOUND = 'found';

    public const NONE = 'none';

    public const UNAVAILABLE = 'unavailable';

    private const MAX_POINTS = 3;

    private const WINDOW_DAYS = 30;

    private const CACHE_DAYS = 7;

    public function __construct(
        private readonly GlmClient $glm,
        private readonly DirectorLookup $directors,
        private readonly RegistryNameMatcher $names,
        private readonly SocialPostDateParser $dates,
    ) {}

    /**
     * @param  string|null  $location  Where the company is (picks the search country and language).
     * @return ActivityBrief
     */
    public function for(Organization $organization, string $company, ?string $website = null, ?string $location = null): array
    {
        $company = trim($company);
        if ($company === '' || trim((string) config('services.serper.api_key')) === '') {
            return $this->brief(self::UNAVAILABLE, []);
        }

        $country = $this->directors->countryFor($location);
        $domain = $this->domain($website);
        $key = 'recent-activity:v1:'.md5(mb_strtolower($company).'|'.$domain.'|'.$country);

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $sources = $this->sources($organization, $company, $domain, $this->directors->searchLocale($country));
        if ($sources === null) {
            // The searches themselves failed: say so, and don't cache a false "nothing happened".
            return $this->brief(self::UNAVAILABLE, []);
        }

        $brief = $sources === []
            ? $this->brief(self::NONE, [])
            : $this->summarize($organization, $company, $sources);

        Cache::put($key, $brief, now()->addDays(self::CACHE_DAYS));

        return $brief;
    }

    /** Cached brief only (no searches), for outreach drafting. */
    public function cached(string $company, ?string $website = null, ?string $location = null): ?array
    {
        $key = 'recent-activity:v1:'.md5(mb_strtolower(trim($company)).'|'.$this->domain($website).'|'.$this->directors->countryFor($location));
        $cached = Cache::get($key);

        return is_array($cached) ? $cached : null;
    }

    /**
     * Dated results from the last 30 days that are about this company, newest first.
     * Null when no search could run.
     *
     * @param  array{gl?: string, hl?: string}  $locale
     * @return list<array{title: string, snippet: string, url: string, source: string, date: string}>|null
     */
    private function sources(Organization $organization, string $company, string $domain, array $locale): ?array
    {
        // News only: a live test showed a site: search of the company's own domain returns
        // evergreen pages Google re-crawled ("Vision 2030", "Annual statements"), not events.
        $requests = ['news' => ['/news', ['q' => '"'.$company.'"', 'num' => 10, 'tbs' => 'qdr:m'] + $locale]];

        $baseUrl = rtrim((string) config('services.serper.base_url'), '/');
        $responses = Http::pool(function ($pool) use ($requests, $baseUrl) {
            foreach ($requests as $name => [$path, $payload]) {
                $pool->as($name)->timeout(20)
                    ->withHeaders(['X-API-KEY' => (string) config('services.serper.api_key'), 'Content-Type' => 'application/json'])
                    ->post($baseUrl.$path, $payload);
            }
        });

        $anySucceeded = false;
        $items = [];
        foreach ($requests as $name => [$path]) {
            $response = $responses[$name] ?? null;
            if (! $response instanceof Response) {
                continue;
            }
            ApiUsage::query()->create([
                'organization_id' => $organization->id,
                'provider' => 'serper',
                'endpoint' => 'recent_activity_'.$name,
                'units' => 1,
                'estimated_cost' => 0.001,
                'meta' => ['status' => $response->status()],
            ]);
            if (! $response->successful()) {
                Log::info('Recent activity search failed', ['status' => $response->status(), 'search' => $name]);

                continue;
            }
            $anySucceeded = true;

            foreach ($response->json($name === 'news' ? 'news' : 'organic') ?? [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $item = $this->item($row, $company);
                if ($item !== null) {
                    $items[$item['url']] = $item;
                }
            }
        }

        if (! $anySucceeded) {
            return null;
        }

        $items = array_values($items);
        usort($items, fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return array_slice($this->oneReportPerStory($items), 0, 8);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{title: string, snippet: string, url: string, source: string, date: string}|null
     */
    private function item(array $row, string $company): ?array
    {
        $url = trim((string) ($row['link'] ?? ''));
        $title = trim((string) ($row['title'] ?? ''));
        $snippet = trim((string) ($row['snippet'] ?? ''));
        if ($url === '' || $title === '') {
            return null;
        }

        // News that only shares a word with the company is someone else's news.
        if (! $this->mentions($title.' '.$snippet, $company)) {
            return null;
        }

        $date = $this->dates->parse(isset($row['date']) ? (string) $row['date'] : null, $snippet);
        if (! $date instanceof CarbonInterface || $date->lt(now()->subDays(self::WINDOW_DAYS)) || $date->gt(now()->addDay())) {
            return null;
        }

        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');

        return [
            'title' => mb_substr($title, 0, 200),
            'snippet' => mb_substr($snippet, 0, 400),
            'url' => $url,
            'source' => $this->publisher(trim((string) ($row['source'] ?? '')), $host),
            'date' => $date->toDateString(),
        ];
    }

    /** The outlet's name; a bare address ("https://thefact.ng/") becomes its host. */
    private function publisher(string $source, string $host): string
    {
        if ($source !== '' && ! preg_match('#^https?://|^www\.#i', $source)) {
            return $source;
        }
        $fromSource = $source !== '' ? (string) (parse_url(str_contains($source, '://') ? $source : 'https://'.$source, PHP_URL_HOST) ?? '') : '';

        return (string) preg_replace('/^www\./i', '', $fromSource !== '' ? $fromSource : $host);
    }

    /**
     * Several outlets covering one event are one point: keep the newest report per story
     * (titles sharing most of their words).
     *
     * @param  list<array{title: string, snippet: string, url: string, source: string, date: string}>  $items
     * @return list<array{title: string, snippet: string, url: string, source: string, date: string}>
     */
    private function oneReportPerStory(array $items): array
    {
        $kept = [];
        $keptWords = [];
        foreach ($items as $item) {
            $words = array_unique(array_filter(
                explode(' ', $this->names->normalize($item['title'])),
                fn (string $w): bool => mb_strlen($w) > 3,
            ));
            foreach ($keptWords as $other) {
                $shared = count(array_intersect($words, $other));
                if ($shared > 0 && $shared / max(1, min(count($words), count($other))) >= 0.5) {
                    continue 2;
                }
            }
            $kept[] = $item;
            $keptWords[] = $words;
        }

        return $kept;
    }

    private function mentions(string $text, string $company): bool
    {
        $core = $this->names->normalize($company);
        if ($core === '') {
            return false;
        }

        return str_contains(' '.$this->names->normalize($text).' ', ' '.$core.' ');
    }

    /**
     * @param  list<array{title: string, snippet: string, url: string, source: string, date: string}>  $sources
     * @return ActivityBrief
     */
    private function summarize(Organization $organization, string $company, array $sources): array
    {
        $fallback = array_map(fn (array $s): array => [
            'date' => $s['date'],
            'text' => $s['title'],
            'source' => $s['source'],
            'url' => $s['url'],
        ], array_slice($sources, 0, self::MAX_POINTS));

        if (! $this->glm->isConfigured()) {
            return $this->brief(self::FOUND, $fallback);
        }

        try {
            $json = $this->glm->chatJson([
                [
                    'role' => 'system',
                    'content' => 'You brief a salesperson on what has happened at one company in the last 30 days. '
                        .'Use ONLY the numbered sources given. Return JSON {"points":[{"source":<number>,"text":"..."}]} with at most 3 points, each about a DIFFERENT event, '
                        .'most useful for a sales conversation first (expansion, new sites, hiring, funding, launches, leadership changes, partnerships, problems). '
                        .'Each text is one plain English sentence under 160 characters in your own words (do not copy the headline): what the company did, '
                        .'with the concrete detail the source gives (where, what, how much). State only what that source says. '
                        .'Skip sources that are not about this company or not news (job-board spam, directories). Never invent dates, numbers or facts. '
                        .'If no source says anything useful, return {"points":[]}.',
                ],
                [
                    'role' => 'user',
                    'content' => json_encode([
                        'company' => $company,
                        'sources' => array_map(fn (array $s, int $i): array => [
                            'number' => $i + 1,
                            'date' => $s['date'],
                            'title' => $s['title'],
                            'snippet' => $s['snippet'],
                            'publisher' => $s['source'],
                        ], $sources, array_keys($sources)),
                    ], JSON_UNESCAPED_UNICODE),
                ],
            ], 'research', $organization, ['timeout' => 40, 'max_tokens' => 700]);
        } catch (\Throwable $e) {
            Log::info('Recent activity summary failed', ['error' => $e->getMessage()]);

            return $this->brief(self::FOUND, $fallback);
        }

        $points = [];
        $used = [];
        foreach (is_array($json['points'] ?? null) ? $json['points'] : [] as $point) {
            $index = (int) ($point['source'] ?? 0) - 1;
            $text = trim((string) ($point['text'] ?? ''));
            // Every point must stand on a real source; one point per source.
            if (! isset($sources[$index]) || isset($used[$index]) || $text === '') {
                continue;
            }
            $used[$index] = true;
            $points[] = [
                'date' => $sources[$index]['date'],
                'text' => mb_substr($text, 0, 220),
                'source' => $sources[$index]['source'],
                'url' => $sources[$index]['url'],
            ];
            if (count($points) === self::MAX_POINTS) {
                break;
            }
        }

        return $this->brief($points === [] ? self::NONE : self::FOUND, $points);
    }

    private function domain(?string $website): string
    {
        $website = trim((string) $website);
        if ($website === '') {
            return '';
        }
        $host = parse_url(str_contains($website, '://') ? $website : 'https://'.$website, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower((string) preg_replace('/^www\./i', '', $host)) : '';
    }

    /**
     * @param  list<ActivityPoint>  $points
     * @return ActivityBrief
     */
    private function brief(string $status, array $points): array
    {
        return ['status' => $status, 'points' => $points, 'generated_at' => now()->toIso8601String()];
    }
}
