<?php

namespace Tests\Feature;

use App\Models\IcpProfile;
use App\Services\Discovery\DTO\IcpBrief;
use App\Services\Enrichment\LeadProfileEnrichmentService;
use App\Services\Enrichment\WebsiteContactCrawler;
use App\Services\Registry\DirectorLookup;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Directors in any country: an official register where one is free, the company's own
 * team pages anywhere, and never someone without a stated role at that company.
 */
class DirectorLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.companies_house.api_key' => 'ch-test-key',
            'services.companies_house.base_url' => 'https://api.company-information.service.gov.uk',
            'services.france_registry.base_url' => 'https://recherche-entreprises.api.gouv.fr',
            'services.serper.api_key' => '',
            'services.glm.api_key' => '',
            'services.hunter.api_key' => '',
            'services.apollo.api_key' => '',
            'services.bytemine.api_key' => '',
            'services.cleanlist.api_key' => '',
        ]);
    }

    private function fakeCompaniesHouse(): void
    {
        Http::fake([
            'api.company-information.service.gov.uk/search/companies*' => Http::response(['items' => [
                ['title' => 'ACME HOLDINGS LIMITED', 'company_number' => '111', 'company_status' => 'active'],
                ['title' => 'ACME LIMITED', 'company_number' => '222', 'company_status' => 'dissolved'],
                ['title' => 'ACME LTD', 'company_number' => '333', 'company_status' => 'active'],
            ]], 200),
            'api.company-information.service.gov.uk/company/333/officers*' => Http::response(['items' => [
                ['name' => 'SMITH, John', 'officer_role' => 'director', 'resigned_on' => '2021-01-01'],
                ['name' => 'JONES, Mary', 'officer_role' => 'secretary'],
                ['name' => 'ACME NOMINEES LTD', 'officer_role' => 'corporate-director'],
                ['name' => 'OKAFOR, Chidi Emeka', 'officer_role' => 'director', 'appointed_on' => '2019-05-01'],
            ]], 200),
            '*' => Http::response([], 404),
        ]);
    }

    public function test_a_uk_company_gets_its_active_director_from_companies_house(): void
    {
        $this->fakeCompaniesHouse();
        [, $org] = $this->actingAsOrgMember();

        $director = app(DirectorLookup::class)->find($org, 'Acme Ltd', 'GB', ['Managing Director / CEO']);

        $this->assertSame('Chidi Okafor', $director['name']);
        $this->assertSame('Director', $director['title']);
        $this->assertSame('Companies House', $director['source']);
        $this->assertStringContainsString('/company/333/officers', $director['source_url']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'search/companies')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('ch-test-key:')));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/company/111/'));
    }

    public function test_the_uk_chief_executive_comes_before_non_executive_directors(): void
    {
        // Live case: Tesco and Ocado returned a non-executive because every officer is "Director".
        Http::fake([
            'api.company-information.service.gov.uk/search/companies*' => Http::response(['items' => [
                ['title' => 'TESCO PLC', 'company_number' => '00445790', 'company_status' => 'active'],
            ]], 200),
            'api.company-information.service.gov.uk/company/00445790/officers*' => Http::response(['items' => [
                ['name' => 'BECKER, Wendy', 'officer_role' => 'director', 'occupation' => 'Non-Executive Director'],
                ['name' => 'ALLAN, Gary', 'officer_role' => 'director', 'occupation' => 'Company Director'],
                ['name' => 'MURPHY, Kenneth', 'officer_role' => 'director', 'occupation' => 'Chief Executive'],
            ]], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();
        $lookup = app(DirectorLookup::class);

        $ceo = $lookup->find($org, 'Tesco PLC', 'GB', ['Managing Director / CEO']);
        $this->assertSame('Kenneth Murphy', $ceo['name']);
        $this->assertSame('Director · Chief Executive', $ceo['title']);

        // Generic occupations add nothing; a non-executive is never the strict answer.
        $names = array_column($lookup->candidates($org, 'Tesco PLC', 'GB', null), 'title', 'name');
        $this->assertSame('Director', $names['Gary Allan']);
        $this->assertSame('Wendy Becker', array_key_last($names));
    }

    public function test_a_large_board_without_occupations_is_only_a_last_resort(): void
    {
        $directors = array_map(fn (string $n): array => ['name' => $n.', Alex', 'officer_role' => 'director'], ['ONE', 'TWO', 'THREE', 'FOUR', 'FIVE']);
        Http::fake([
            'api.company-information.service.gov.uk/search/companies*' => Http::response(['items' => [
                ['title' => 'BIGCO PLC', 'company_number' => '555', 'company_status' => 'active'],
            ]], 200),
            'api.company-information.service.gov.uk/company/555/officers*' => Http::response(['items' => $directors], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();
        $lookup = app(DirectorLookup::class);

        // The register can't say who the CEO is: the web search decides, the register is the fallback.
        $this->assertNull($lookup->find($org, 'Bigco PLC', 'GB', ['CEO']));
        $this->assertSame('Board member', $lookup->find($org, 'Bigco PLC', 'GB', ['CEO'], null, strict: false)['title']);
    }

    public function test_a_registered_director_is_not_passed_off_as_a_functional_head(): void
    {
        $this->fakeCompaniesHouse();
        [, $org] = $this->actingAsOrgMember();
        $lookup = app(DirectorLookup::class);

        $this->assertNull($lookup->find($org, 'Acme Ltd', 'GB', ['Head of Sales', 'Supply Chain Director']));
        // Only after every other route failed: a registered officer, with the role the register states.
        $this->assertSame('Director', $lookup->find($org, 'Acme Ltd', 'GB', ['Head of Sales'], null, strict: false)['title']);
    }

    public function test_a_french_company_gets_its_dirigeant_without_a_key(): void
    {
        Http::fake([
            'recherche-entreprises.api.gouv.fr/search*' => Http::response(['results' => [[
                'nom_complet' => 'LUMIERE INDUSTRIES',
                'nom_raison_sociale' => 'LUMIERE INDUSTRIES',
                'siren' => '424622884',
                'etat_administratif' => 'A',
                'dirigeants' => [
                    ['nom' => 'HOLDING LUMIERE', 'type_dirigeant' => 'personne morale', 'qualite' => 'Président'],
                    ['nom' => 'MARTIN', 'prenoms' => 'Claire Anne', 'qualite' => 'Directeur Général', 'type_dirigeant' => 'personne physique'],
                ],
            ]]], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();

        $director = app(DirectorLookup::class)->find($org, 'Lumière Industries SAS', 'FR', ['CEO']);

        $this->assertSame('Claire Martin', $director['name']);
        $this->assertSame('Directeur Général', $director['title']);
        $this->assertSame('https://annuaire-entreprises.data.gouv.fr/entreprise/424622884', $director['source_url']);
    }

    public function test_a_same_name_company_in_another_town_is_not_taken(): void
    {
        // Live case: "MICHELIN" in Gruffy (a one-person firm) is not the tyre group in Clermont-Ferrand.
        Http::fake([
            'recherche-entreprises.api.gouv.fr/search*' => Http::response(['results' => [[
                'nom_complet' => 'MICHELIN',
                'nom_raison_sociale' => 'MICHELIN',
                'siren' => '424622884',
                'etat_administratif' => 'A',
                'siege' => ['libelle_commune' => 'GRUFFY'],
                'dirigeants' => [['nom' => 'MICHELIN', 'prenoms' => 'DENIS', 'qualite' => 'Gérant', 'type_dirigeant' => 'personne physique']],
            ]]], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();
        $lookup = app(DirectorLookup::class);

        $this->assertNull($lookup->find($org, 'Michelin', 'FR', ['CEO'], location: 'Clermont-Ferrand, France'));
        $this->assertSame('Denis Michelin', $lookup->find($org, 'Michelin', 'FR', ['CEO'], location: 'Gruffy, France')['name']);
    }

    public function test_namesakes_resolve_to_the_large_company_or_not_at_all(): void
    {
        // Live case: "DANONE" (large company) and "DANONE SAS" (unclassified) both read as "Danone" in Paris.
        $result = fn (string $name, string $siren, ?string $category, int $sites, string $person): array => [
            'nom_complet' => $name, 'nom_raison_sociale' => $name, 'siren' => $siren, 'etat_administratif' => 'A',
            'categorie_entreprise' => $category, 'nombre_etablissements_ouverts' => $sites,
            'siege' => ['libelle_commune' => 'PARIS'],
            'dirigeants' => [['nom' => $person, 'prenoms' => 'ALEX', 'qualite' => 'Directeur général', 'type_dirigeant' => 'personne physique']],
        ];
        Http::fake(['recherche-entreprises.api.gouv.fr/search*' => Http::sequence()
            ->push(['results' => [$result('DANONE', '552032534', 'GE', 3, 'REAL'), $result('DANONE SAS', '994114783', null, 1, 'SHELL')]], 200)
            ->push(['results' => [$result('ACME', '111', 'PME', 1, 'ONE'), $result('ACME SAS', '222', 'PME', 1, 'TWO')]], 200)]);
        [, $org] = $this->actingAsOrgMember();
        $lookup = app(DirectorLookup::class);

        $this->assertSame('Alex Real', $lookup->find($org, 'Danone', 'FR', ['CEO'], location: 'Paris, France')['name']);
        $this->assertNull($lookup->find($org, 'Acme', 'FR', ['CEO'], location: 'Paris, France'));
    }

    public function test_the_person_who_runs_the_company_comes_before_a_deputy(): void
    {
        Http::fake([
            'recherche-entreprises.api.gouv.fr/search*' => Http::response(['results' => [[
                'nom_complet' => 'DECATHLON',
                'nom_raison_sociale' => 'DECATHLON',
                'siren' => '306138900',
                'etat_administratif' => 'A',
                'dirigeants' => [
                    ['nom' => 'LECLERCQ', 'prenoms' => 'JULIEN', 'qualite' => 'Président du conseil d’administration', 'type_dirigeant' => 'personne physique'],
                    ['nom' => 'BROSSE', 'prenoms' => 'FABIEN', 'qualite' => 'Directeur général délégué', 'type_dirigeant' => 'personne physique'],
                    ['nom' => 'DUPONT', 'prenoms' => 'MARIE', 'qualite' => 'Directeur général', 'type_dirigeant' => 'personne physique'],
                ],
            ]]], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();

        $this->assertSame('Marie Dupont', app(DirectorLookup::class)->find($org, 'Decathlon', 'FR', ['CEO'])['name']);
    }

    public function test_a_country_without_a_register_uses_the_company_team_page(): void
    {
        Http::fake();
        $this->mock(WebsiteContactCrawler::class, function (MockInterface $mock): void {
            $mock->shouldReceive('crawl')->with('https://kanofoods.ng')->andReturn(['people' => [
                ['name' => 'Amina Bello', 'title' => 'Head of Marketing', 'email' => null, 'phone' => null, 'source_url' => 'https://kanofoods.ng/team'],
                ['name' => 'Ibrahim Musa', 'title' => 'Managing Director', 'email' => null, 'phone' => null, 'source_url' => 'https://kanofoods.ng/team'],
            ]]);
        });
        [, $org] = $this->actingAsOrgMember();

        $director = app(DirectorLookup::class)->find($org, 'Kano Foods', 'NG', ['CEO', 'Managing Director'], 'https://kanofoods.ng');

        $this->assertSame('Ibrahim Musa', $director['name']);
        $this->assertSame('Company website', $director['source']);
        Http::assertNothingSent();
    }

    public function test_no_key_or_a_rate_limit_quietly_finds_nobody(): void
    {
        [, $org] = $this->actingAsOrgMember();

        config(['services.companies_house.api_key' => '']);
        Http::fake();
        $this->assertNull(app(DirectorLookup::class)->find($org, 'Acme Ltd', 'GB', ['CEO']));
        Http::assertNothingSent();

        config(['services.companies_house.api_key' => 'ch-test-key']);
        Http::fake(['*' => Http::response(['error' => 'rate limited'], 429)]);
        $this->assertNull(app(DirectorLookup::class)->find($org, 'Beta Trading Ltd', 'GB', ['CEO']));
    }

    public function test_the_decision_maker_lookup_uses_the_register_and_records_the_source(): void
    {
        $this->fakeCompaniesHouse();
        [, $org] = $this->actingAsOrgMember();
        $icp = IcpProfile::query()->create([
            'organization_id' => $org->id,
            'name' => 'UK',
            'is_active' => true,
            'config' => array_merge(IcpProfile::defaultConfig(), ['territories' => ['England'], 'decisionMakers' => ['CEO']]),
        ]);

        $service = app(LeadProfileEnrichmentService::class);
        $service->setDeferContactWaterfall(true);
        $found = $service->enrichCompanyDecisionMaker($org, $icp, 'Acme Ltd', IcpBrief::fromIcpProfile($icp), ['company' => 'Acme Ltd', 'location' => 'London, UK']);

        $this->assertSame('Chidi Okafor', $found['contact_person']);
        $this->assertSame('Director', $found['title']);
        $this->assertSame('Companies House', $found['decision_maker_source']);
    }

    public function test_a_bare_name_from_search_loses_to_a_register_entry_with_a_role(): void
    {
        config(['services.serper.api_key' => 'test-serper', 'services.serper.base_url' => 'https://google.serper.dev']);
        $directors = array_map(fn (string $n): array => ['name' => $n.', Alex', 'officer_role' => 'director'], ['ONE', 'TWO', 'THREE', 'FOUR']);
        Http::fake([
            'api.company-information.service.gov.uk/search/companies*' => Http::response(['items' => [
                ['title' => 'BIGCO PLC', 'company_number' => '555', 'company_status' => 'active'],
            ]], 200),
            'api.company-information.service.gov.uk/company/555/officers*' => Http::response(['items' => $directors], 200),
            'google.serper.dev/*' => Http::response(['organic' => [
                ['title' => 'Gordon Gafa - Bigco | LinkedIn', 'link' => 'https://uk.linkedin.com/in/gordon-gafa', 'snippet' => 'Bigco. London.'],
            ]], 200),
        ]);
        [, $org] = $this->actingAsOrgMember();
        $icp = IcpProfile::query()->create([
            'organization_id' => $org->id, 'name' => 'UK', 'is_active' => true,
            'config' => array_merge(IcpProfile::defaultConfig(), ['territories' => ['United Kingdom'], 'decisionMakers' => ['CEO']]),
        ]);

        $service = app(LeadProfileEnrichmentService::class);
        $service->setDeferContactWaterfall(true);
        $found = $service->enrichCompanyDecisionMaker($org, $icp, 'Bigco PLC', IcpBrief::fromIcpProfile($icp), ['company' => 'Bigco PLC', 'location' => 'London, UK']);

        $this->assertSame('Alex One', $found['contact_person']);
        $this->assertSame('Board member', $found['title']);
        $this->assertSame('Companies House', $found['decision_maker_source']);
    }

    public function test_the_web_search_runs_in_the_companys_language(): void
    {
        config(['services.serper.api_key' => 'test-serper', 'services.serper.base_url' => 'https://google.serper.dev']);
        Http::fake(['google.serper.dev/*' => Http::response(['organic' => []], 200)]);
        [, $org] = $this->actingAsOrgMember();
        $icp = IcpProfile::query()->create([
            'organization_id' => $org->id,
            'name' => 'DE',
            'is_active' => true,
            'config' => array_merge(IcpProfile::defaultConfig(), ['territories' => ['Germany'], 'decisionMakers' => ['Managing Director / CEO']]),
        ]);

        app(LeadProfileEnrichmentService::class)->enrichCompanyDecisionMaker($org, $icp, 'Müller Maschinenbau GmbH', IcpBrief::fromIcpProfile($icp), ['company' => 'Müller Maschinenbau GmbH']);

        Http::assertSent(fn (Request $request) => str_contains((string) $request['q'], 'Geschäftsführer')
            && str_contains((string) $request['q'], '"Managing Director" OR "CEO"')
            && $request['gl'] === 'de' && $request['hl'] === 'de');
    }
}
