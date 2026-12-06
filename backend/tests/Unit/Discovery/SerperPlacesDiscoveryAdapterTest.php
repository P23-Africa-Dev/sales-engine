<?php

namespace Tests\Unit\Discovery;

use App\Models\IcpProfile;
use App\Services\Discovery\Adapters\SerperPlacesDiscoveryAdapter;
use App\Services\Discovery\DTO\IcpBrief;
use App\Services\Discovery\DTO\SearchContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SerperPlacesDiscoveryAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.serper.api_key' => 'test-serper', 'services.serper.base_url' => 'https://google.serper.dev']);
    }

    private function brief(string $query, string $mode): IcpBrief
    {
        return IcpBrief::fromIcpProfile(new IcpProfile([
            'name' => 'Lagos Logistics',
            'config' => array_merge(IcpProfile::defaultConfig(), [
                'industries' => ['Logistics'],
                'territories' => ['Lagos, NG'],
            ]),
        ]), $query, $mode);
    }

    public function test_maps_listings_into_located_company_hits_with_phone(): void
    {
        Http::fake([
            'google.serper.dev/places' => Http::response(['places' => [[
                'title' => 'SwiftHaul Logistics',
                'address' => '12 Admiralty Way, Lekki, Lagos, Nigeria',
                'category' => 'Logistics service',
                'phoneNumber' => '+234 803 555 0101',
                'website' => 'https://swifthaul.ng',
                'rating' => 4.6,
                'ratingCount' => 88,
                'cid' => '123',
            ]]], 200),
        ]);

        $hits = app(SerperPlacesDiscoveryAdapter::class)->search(
            $this->brief('freight forwarders in Lagos', 'companies'),
            new SearchContext(1, null, 12, 'generate_leads'),
        );

        $this->assertCount(1, $hits);
        $hit = $hits->first();
        $this->assertSame('SwiftHaul Logistics', $hit->name);
        $this->assertSame('https://swifthaul.ng', $hit->website);
        $this->assertStringContainsString('Lagos', (string) $hit->location);
        $this->assertSame('+234 803 555 0101', $hit->meta['phone']);
        Http::assertSent(fn (Request $request) => $request['q'] === 'freight forwarders in Lagos, NG');
    }

    /**
     * @param  list<string>  $territories
     */
    private function companyBrief(array $territories): IcpBrief
    {
        return IcpBrief::fromIcpProfile(new IcpProfile([
            'name' => 'Distributors',
            'config' => array_merge(IcpProfile::defaultConfig(), [
                'industries' => ['FMCG & Retail'],
                'territories' => $territories,
            ]),
        ]), 'FMCG distributors', 'companies');
    }

    public function test_a_country_is_searched_in_its_main_business_cities_in_the_local_language(): void
    {
        $plan = app(SerperPlacesDiscoveryAdapter::class)->queryPlan($this->companyBrief(['Nigeria', 'Germany']), 'FMCG distributors');

        $this->assertSame([
            ['q' => 'FMCG distributors in Lagos, Nigeria', 'gl' => 'ng', 'hl' => 'en'],
            ['q' => 'FMCG distributors in Abuja, Nigeria', 'gl' => 'ng', 'hl' => 'en'],
            ['q' => 'FMCG distributors in Kano, Nigeria', 'gl' => 'ng', 'hl' => 'en'],
            ['q' => 'FMCG distributors in Berlin, Germany', 'gl' => 'de', 'hl' => 'de'],
            ['q' => 'FMCG distributors in Munich, Germany', 'gl' => 'de', 'hl' => 'de'],
            ['q' => 'FMCG distributors in Hamburg, Germany', 'gl' => 'de', 'hl' => 'de'],
        ], $plan);
    }

    public function test_a_named_city_or_unknown_place_is_searched_as_written(): void
    {
        $plan = app(SerperPlacesDiscoveryAdapter::class)->queryPlan($this->companyBrief(['Accra', 'Atlantis']), 'FMCG distributors');

        $this->assertSame([
            ['q' => 'FMCG distributors in Accra', 'gl' => 'gh', 'hl' => 'en'],
            ['q' => 'FMCG distributors in Atlantis'],
        ], $plan);
    }

    public function test_a_second_page_is_fetched_only_when_the_first_is_full_and_duplicates_merge(): void
    {
        config(['services.serper.places_cities' => 2, 'services.serper.places_pages' => 2]);
        $place = fn (string $title, string $cid): array => ['title' => $title, 'cid' => $cid, 'address' => 'Lagos, Nigeria', 'phoneNumber' => '+234 1 000 0000'];
        $fullPage = array_map(fn (int $i): array => $place("Lagos Distributor {$i}", "L{$i}"), range(1, 10));

        Http::fake(function (Request $request) use ($fullPage, $place) {
            $page = (int) ($request['page'] ?? 1);
            if (str_contains((string) $request['q'], 'Lagos')) {
                return Http::response(['places' => $page === 1 ? $fullPage : [$place('Lagos Distributor 11', 'L11')]], 200);
            }

            // Abuja: a short page, plus a chain branch already found in Lagos.
            return Http::response(['places' => [$place('Abuja Wholesale', 'A1'), $place('Lagos Distributor 1', 'A2')]], 200);
        });

        $hits = app(SerperPlacesDiscoveryAdapter::class)->search(
            $this->companyBrief(['Nigeria']),
            new SearchContext(1, null, 40, 'generate_leads'),
        );

        // Lagos page 1 + page 2, Abuja page 1 only: 3 calls, 12 unique companies.
        Http::assertSentCount(3);
        $this->assertCount(12, $hits);
        Http::assertSent(fn (Request $request) => ($request['page'] ?? null) === 2 && str_contains((string) $request['q'], 'Lagos'));
        Http::assertNotSent(fn (Request $request) => ($request['page'] ?? null) === 2 && str_contains((string) $request['q'], 'Abuja'));
    }

    public function test_a_google_redirect_is_not_the_businesss_website(): void
    {
        $hit = app(SerperPlacesDiscoveryAdapter::class)->mapPlace([
            'title' => 'Metro Logistics',
            'phoneNumber' => '0710 977873',
            'website' => 'https://www.google.com/goto?url=CAESXAHEIkXX',
        ]);

        $this->assertNull($hit->website);
        $this->assertSame('0710 977873', $hit->meta['phone']);
    }

    public function test_people_searches_do_not_call_places(): void
    {
        Http::fake();

        $hits = app(SerperPlacesDiscoveryAdapter::class)->search(
            $this->brief('freight forwarders in Lagos', 'people'),
            new SearchContext(1, null, 12, 'generate_leads'),
        );

        $this->assertCount(0, $hits);
        Http::assertNothingSent();
    }
}
