<?php

namespace App\Services\Registry;

use App\Models\ApiUsage;
use App\Models\Organization;
use App\Services\Registry\Contracts\CompanyRegistry;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * France's public company search (recherche-entreprises.api.gouv.fr): free, no key.
 * Each result lists its current "dirigeants" with their registered role.
 */
class FranceRegistry implements CompanyRegistry
{
    public function __construct(private readonly RegistryNameMatcher $names) {}

    public function label(): string
    {
        return 'Annuaire des Entreprises (France)';
    }

    public function countries(): array
    {
        return ['FR'];
    }

    public function isPaid(): bool
    {
        return false;
    }

    public function isConfigured(): bool
    {
        return (bool) config('services.france_registry.enabled', true);
    }

    public function lookup(Organization $organization, string $companyName, ?string $location = null): ?array
    {
        try {
            $response = Http::timeout(15)
                ->acceptJson()
                ->get(rtrim((string) config('services.france_registry.base_url'), '/').'/search', [
                    'q' => $companyName,
                    'per_page' => 10,
                ]);
        } catch (\Throwable $e) {
            Log::info('France company search failed', ['error' => $e->getMessage()]);

            return null;
        }

        ApiUsage::query()->create([
            'organization_id' => $organization->id,
            'provider' => 'france_registry',
            'endpoint' => 'search',
            'units' => 1,
            'estimated_cost' => 0,
            'meta' => ['status' => $response->status()],
        ]);

        if (! $response->successful()) {
            return null;
        }

        $sameName = collect($response->json('results') ?? [])
            ->filter(fn ($item): bool => is_array($item)
                && ($item['etat_administratif'] ?? 'A') === 'A'
                && trim((string) ($item['siren'] ?? '')) !== ''
                && ($this->names->same((string) ($item['nom_raison_sociale'] ?? ''), $companyName)
                    || $this->names->same((string) ($item['nom_complet'] ?? ''), $companyName)))
            ->values();

        // French names are not unique ("MICHELIN" is also a one-person firm in Gruffy).
        // With a known town, the head office must be there; without one, only an
        // unambiguous name is trusted.
        $town = $this->town($location);
        if ($town !== '') {
            $sameName = $sameName->filter(fn (array $item): bool => $this->sameTown((string) ($item['siege']['libelle_commune'] ?? ''), $town))->values();
        }
        $match = $this->clearestMatch($sameName->all());
        if ($match === null) {
            return null;
        }

        $people = [];
        foreach ($match['dirigeants'] ?? [] as $officer) {
            if (! is_array($officer) || ($officer['type_dirigeant'] ?? '') !== 'personne physique') {
                continue;
            }
            $name = $this->names->personName((string) ($officer['nom'] ?? ''), (string) ($officer['prenoms'] ?? ''));
            $role = trim((string) ($officer['qualite'] ?? ''));
            if ($name === '' || $role === '') {
                continue;
            }
            $people[] = ['name' => $name, 'role' => $role];
        }

        return [
            'company' => (string) ($match['nom_complet'] ?? $companyName),
            'url' => 'https://annuaire-entreprises.data.gouv.fr/entreprise/'.rawurlencode((string) $match['siren']),
            'officers' => $people,
        ];
    }

    /** INSEE size category: large (GE) and mid-size (ETI) groups outrank small (PME) and unclassified entities. */
    private const CATEGORY_RANK = ['GE' => 3, 'ETI' => 2, 'PME' => 1];

    /**
     * One entity, or the one that clearly stands out from its namesakes ("DANONE", a large
     * company, over "DANONE SAS", an unclassified shell). Two equal candidates: no guess.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function clearestMatch(array $candidates): ?array
    {
        if (count($candidates) <= 1) {
            return $candidates[0] ?? null;
        }

        $weight = fn (array $item): array => [
            self::CATEGORY_RANK[(string) ($item['categorie_entreprise'] ?? '')] ?? 0,
            (int) ($item['nombre_etablissements_ouverts'] ?? 0),
        ];
        usort($candidates, fn (array $a, array $b): int => $weight($b) <=> $weight($a));

        return $weight($candidates[0]) === $weight($candidates[1]) ? null : $candidates[0];
    }

    /** The town part of a location ("Clermont-Ferrand, France" → "clermont ferrand"); '' for a bare country. */
    private function town(?string $location): string
    {
        $first = trim(explode(',', (string) $location)[0]);
        $normalized = $this->names->normalize($first);

        return in_array($normalized, ['', 'france', 'fr', 'republique francaise'], true) ? '' : $normalized;
    }

    private function sameTown(string $registered, string $town): bool
    {
        $registered = $this->names->normalize($registered);

        return $registered !== '' && (str_contains($registered, $town) || str_contains($town, $registered));
    }
}
