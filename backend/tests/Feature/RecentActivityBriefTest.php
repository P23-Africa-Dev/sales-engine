<?php

namespace Tests\Feature;

use App\Models\IcpProfile;
use App\Models\Lead;
use App\Models\SocialSignal;
use App\Services\Outreach\OutreachDraftService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The "last 30 days" brief: dated points about this company only, each on a real source,
 * honest when there is nothing, and used by outreach drafting once opened.
 */
class RecentActivityBriefTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.serper.api_key' => 'test-serper',
            'services.serper.base_url' => 'https://google.serper.dev',
            'services.glm.api_key' => 'test-glm-key',
        ]);
        Cache::flush();
    }

    private function signal(int $orgId): SocialSignal
    {
        $icp = IcpProfile::query()->create([
            'organization_id' => $orgId,
            'name' => 'ICP',
            'is_active' => true,
            'config' => IcpProfile::defaultConfig(),
        ]);

        return SocialSignal::query()->create([
            'organization_id' => $orgId,
            'icp_profile_id' => $icp->id,
            'post_url' => 'https://news.example/kano',
            'content_hash' => 'h1',
            'platform' => 'news',
            'source_label' => 'News',
            'source_icon' => 'news',
            'post_text' => 'Kano Foods opens warehouse',
            'company_name' => 'Kano Foods',
            'territory' => 'Nigeria',
            'meta' => ['firmographics' => ['website' => 'https://www.kanofoods.ng', 'headquarters' => 'Kano, Nigeria']],
        ]);
    }

    private function fakeSearches(array $glmPoints): void
    {
        Http::fake([
            'google.serper.dev/news' => Http::response(['news' => [
                ['title' => 'Kano Foods opens new distribution warehouse in Kano', 'snippet' => 'Kano Foods said the site doubles capacity.', 'link' => 'https://businessday.ng/kano-foods-warehouse', 'source' => 'BusinessDay', 'date' => '3 days ago'],
                ['title' => 'Kano Foods new distribution warehouse opens in Kano state', 'snippet' => 'Kano Foods unveiled the warehouse.', 'link' => 'https://thefact.ng/kano-foods', 'source' => 'https://thefact.ng/', 'date' => '3 days ago'],
                ['title' => 'Kano Foods hiring Head of Logistics', 'snippet' => 'Kano Foods is recruiting a Head of Logistics.', 'link' => 'https://jobs.example/kano-foods-logistics', 'source' => 'https://www.jobs.example/', 'date' => '5 days ago'],
                ['title' => 'Kano weather update', 'snippet' => 'Rain expected in Kano state.', 'link' => 'https://weather.example/kano', 'source' => 'Weather', 'date' => '1 day ago'],
                ['title' => 'Kano Foods annual results', 'snippet' => 'Kano Foods posted results.', 'link' => 'https://old.example/results', 'source' => 'Old News', 'date' => now()->subDays(60)->format('M j, Y')],
            ]], 200),
            'api.z.ai/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['points' => $glmPoints])]]]], 200),
        ]);
    }

    public function test_the_brief_has_dated_points_on_real_sources_about_this_company_only(): void
    {
        [, $org] = $this->actingAsOrgMember();
        $signal = $this->signal($org->id);
        $this->fakeSearches([
            ['source' => 1, 'text' => 'Opened a new distribution warehouse in Kano.'],
            ['source' => 2, 'text' => 'Hiring a Head of Logistics.'],
            ['source' => 9, 'text' => 'Invented point with no source.'],
        ]);

        $response = $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity");

        $response->assertOk()->assertJsonPath('data.status', 'found');
        $points = $response->json('data.points');
        // Newest first, one report per story, and the point with no real source is dropped.
        $this->assertCount(2, $points);
        $this->assertSame('https://businessday.ng/kano-foods-warehouse', $points[0]['url']);
        $this->assertSame('BusinessDay', $points[0]['source']);
        $this->assertSame(now()->subDays(3)->toDateString(), $points[0]['date']);
        $this->assertSame('https://jobs.example/kano-foods-logistics', $points[1]['url']);
        $this->assertSame('jobs.example', $points[1]['source']);

        // The AI only saw this company's news from the last 30 days.
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.z.ai')
            && str_contains($request->body(), 'opens new distribution warehouse')
            && ! str_contains($request->body(), 'thefact.ng')
            && ! str_contains($request->body(), 'weather')
            && ! str_contains($request->body(), 'annual results'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/news') && $request['gl'] === 'ng' && $request['tbs'] === 'qdr:m');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/search'));

        // Opened again: served from the cache, no new searches.
        Http::fake();
        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity")->assertJsonPath('data.status', 'found');
        Http::assertNothingSent();
    }

    public function test_nothing_recent_is_said_plainly(): void
    {
        [, $org] = $this->actingAsOrgMember();
        $signal = $this->signal($org->id);
        Http::fake(['google.serper.dev/*' => Http::response(['news' => [], 'organic' => []], 200)]);

        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity")
            ->assertOk()
            ->assertJsonPath('data.status', 'none')
            ->assertJsonPath('data.points', []);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.z.ai'));
    }

    public function test_failed_searches_are_not_cached_as_nothing_happened(): void
    {
        [, $org] = $this->actingAsOrgMember();
        $signal = $this->signal($org->id);
        $down = true;
        Http::fake(function (Request $request) use (&$down) {
            if ($down) {
                return Http::response([], 503);
            }
            if (str_contains($request->url(), 'api.z.ai')) {
                return Http::response(['choices' => [['message' => ['content' => json_encode(['points' => [['source' => 1, 'text' => 'Opened a new warehouse.']]])]]]], 200);
            }

            return Http::response(['news' => [['title' => 'Kano Foods opens warehouse', 'snippet' => 'Kano Foods expands.', 'link' => 'https://businessday.ng/k', 'source' => 'BusinessDay', 'date' => '2 days ago']], 'organic' => []], 200);
        });

        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity")
            ->assertJsonPath('data.status', 'unavailable');

        $down = false;
        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity")
            ->assertJsonPath('data.status', 'found');
    }

    public function test_another_organizations_record_is_not_found(): void
    {
        [, $other] = $this->actingAsOrgMember();
        $signal = $this->signal($other->id);
        [, $org] = $this->actingAsOrgMember();
        Http::fake();

        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/opportunities/{$signal->id}/recent-activity")->assertNotFound();
    }

    public function test_a_lead_gets_a_brief_and_outreach_drafting_uses_it_once_opened(): void
    {
        [$user, $org] = $this->actingAsOrgMember();
        $icp = IcpProfile::query()->create(['organization_id' => $org->id, 'name' => 'ICP', 'is_active' => true, 'config' => IcpProfile::defaultConfig()]);
        $lead = Lead::query()->create([
            'organization_id' => $org->id,
            'icp_profile_id' => $icp->id,
            'name' => 'Kano Foods',
            'source' => 'web',
            'score' => 80,
            'meta' => ['company' => 'Kano Foods', 'website' => 'https://www.kanofoods.ng', 'location' => 'Kano, Nigeria'],
        ]);
        $this->fakeSearches([['source' => 1, 'text' => 'Opened a new distribution warehouse in Kano.']]);

        $this->withHeaders($this->orgHeaders($org))->getJson("/api/v1/leads/{$lead->id}/recent-activity")
            ->assertOk()->assertJsonPath('data.points.0.text', 'Opened a new distribution warehouse in Kano.');

        Http::fake(['api.z.ai/*' => Http::response(['choices' => [['message' => ['content' => 'Hello']]]], 200)]);
        $method = new \ReflectionMethod(OutreachDraftService::class, 'compose');
        $method->invoke(app(OutreachDraftService::class), $org, $icp, 'Introduce us', 'email', [$lead], null);

        Http::assertSent(fn (Request $request) => str_contains($request->body(), 'recent_activity')
            && str_contains($request->body(), 'Opened a new distribution warehouse in Kano.'));
    }
}
