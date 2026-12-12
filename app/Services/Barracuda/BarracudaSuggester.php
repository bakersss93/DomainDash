<?php

namespace App\Services\Barracuda;

use App\Models\Client;
use App\Services\Microsoft\Partner\PartnerTenantSuggester;
use Illuminate\Support\Collection;

/** Suggests the DomainDash client a Barracuda account probably belongs to, by name similarity. Suggestions only. */
class BarracudaSuggester
{
    /**
     * @param  Collection<int,Client>  $candidates  clients that have no account yet
     * @return array{client:Client,score:float,reason:string}|null
     */
    public function suggest(?string $accountName, Collection $candidates): ?array
    {
        if (trim((string) $accountName) === '') {
            return null;
        }

        $best = null;
        foreach ($candidates as $client) {
            $score = PartnerTenantSuggester::nameSimilarity((string) $accountName, (string) $client->business_name);
            if ($score >= PartnerTenantSuggester::NAME_THRESHOLD && ($best === null || $score > $best['score'])) {
                $best = ['client' => $client, 'score' => round($score, 2), 'reason' => 'Name similarity '.round($score * 100).'%'];
            }
        }

        return $best;
    }
}
