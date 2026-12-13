<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One staff-only row in a connection's "Last sign-in attempts". See App\Services\Saml\SamlDiagnostics. */
class SamlLoginDiagnostic extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'authn_instant' => 'datetime',
            'groups_claim_present' => 'boolean',
            'groups_look_like_names' => 'boolean',
            'groups_overage' => 'boolean',
            'groups' => 'array',
            'roles' => 'array',
        ];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SamlConnection::class, 'saml_connection_id');
    }

    public function isSuccess(): bool
    {
        return $this->outcome === 'success';
    }
}
