<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\SocialSignal;
use App\Services\Research\RecentActivityBrief;
use App\Support\OrgContext;
use Illuminate\Http\JsonResponse;

/**
 * The "last 30 days" brief on an opportunity or a lead, built when someone opens it.
 */
class RecentActivityController extends Controller
{
    public function __construct(private readonly RecentActivityBrief $briefs) {}

    public function forOpportunity(int $id): JsonResponse
    {
        $org = OrgContext::require();
        $signal = SocialSignal::query()->where('organization_id', $org->id)->findOrFail($id);
        $firmographics = is_array($signal->meta['firmographics'] ?? null) ? $signal->meta['firmographics'] : [];

        return response()->json(['data' => $this->briefs->for(
            $org,
            (string) $signal->company_name,
            isset($firmographics['website']) ? (string) $firmographics['website'] : null,
            (string) ($firmographics['headquarters'] ?? $signal->territory ?? ''),
        )]);
    }

    public function forLead(int $id): JsonResponse
    {
        $org = OrgContext::require();
        $lead = Lead::query()->where('organization_id', $org->id)->findOrFail($id);
        $meta = is_array($lead->meta) ? $lead->meta : [];
        $company = trim((string) ($meta['company'] ?? $lead->company?->name ?? ''));

        return response()->json(['data' => $this->briefs->for(
            $org,
            $company,
            isset($meta['website']) ? (string) $meta['website'] : $lead->company?->website,
            isset($meta['location']) ? (string) $meta['location'] : null,
        )]);
    }
}
