<?php

namespace App\Services\Registry\Contracts;

use App\Models\Organization;

/**
 * An official company register (or a paid data partner over one) that can name a
 * company's current officers. Each country plugs in its own adapter; countries without
 * one fall back to the universal lookup in DirectorLookup.
 *
 * @phpstan-type RegistryOfficer array{name: string, role: string}
 * @phpstan-type RegistryRecord array{company: string, url: string, officers: list<RegistryOfficer>}
 */
interface CompanyRegistry
{
    /** Shown to users as the source, e.g. "Companies House". */
    public function label(): string;

    /** ISO 3166-1 alpha-2 country codes this register covers, upper case. */
    public function countries(): array;

    /** Free official registers are tried before paid partners. */
    public function isPaid(): bool;

    public function isConfigured(): bool;

    /**
     * The registered company that is this company, with its current officers (natural
     * persons only). Null when no registered company clearly matches: same name, and the
     * same town when one is known. Registers where names are not unique must not guess.
     *
     * @param  string|null  $location  Where the company is, as known ("Clermont-Ferrand, France").
     * @return RegistryRecord|null
     */
    public function lookup(Organization $organization, string $companyName, ?string $location = null): ?array;
}
