<?php

namespace Tests\Feature;

use App\Models\ChatSession;
use App\Models\IcpProfile;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Many local businesses in our markets are on Google Maps with a phone line but no
 * website. They are real companies and must come back as leads, not be dropped.
 */
class MapsOnlyBusinessLeadTest extends TestCase
{
    public function test_a_maps_business_without_a_website_becomes_a_lead_with_its_phone_line(): void
    {
        config([
            'services.serper.api_key' => 'test-serper',
            'services.serper.base_url' => 'https://google.serper.dev',
            'services.glm.api_key' => '',
            'services.apollo.api_key' => '',
            'services.hunter.api_key' => '',
            'services.bytemine.api_key' => '',
            'services.cleanlist.api_key' => '',
            'services.youtube.api_key' => '',
            'services.x.bearer_token' => '',
            'services.meta.access_token' => '',
            'queue.default' => 'sync',
        ]);

        [$user, $org] = $this->actingAsOrgMember();
        IcpProfile::query()->create([
            'organization_id' => $org->id,
            'name' => 'Lagos distributors',
            'is_active' => true,
            'config' => array_merge(IcpProfile::defaultConfig(), [
                'industries' => ['FMCG & Retail'],
                'territories' => ['Lagos, NG'],
                'minMatchScore' => 1,
                'enrichContactDetails' => false,
            ]),
        ]);
        $session = ChatSession::query()->create(['organization_id' => $org->id, 'user_id' => $user->id, 'title' => 'Maps']);

        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/places')) {
                return Http::response(['places' => [[
                    'title' => 'Mama Nkechi Provisions Wholesale',
                    'address' => '14 Idumota Market Road, Lagos Island, Lagos, Nigeria',
                    'category' => 'Wholesaler',
                    'phoneNumber' => '0803 555 0199',
                    'cid' => '987',
                ]]], 200);
            }

            return Http::response(['organic' => []], 200);
        });

        $response = $this->withHeaders($this->orgHeaders($org))
            ->postJson("/api/v1/chat/sessions/{$session->id}/messages", [
                'body' => 'FMCG wholesale distributors in Lagos',
                'intent' => 'generate_leads',
            ]);

        $response->assertOk();
        $leads = collect($response->json('data.assistant_message.leads') ?? []);
        $lead = $leads->first(fn (array $lead): bool => str_contains((string) ($lead['name'] ?? $lead['company'] ?? ''), 'Mama Nkechi'));

        $this->assertNotNull($lead, 'The Maps-only business should be a lead. Got: '.$leads->pluck('name')->implode(', '));
        $this->assertStringContainsString('803', json_encode($lead));
    }
}
