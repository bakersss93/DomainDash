<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Per client: consent status for the licensing app in the customer tenant and the outcome of the last sync. */
class M365TenantState extends Model
{
    public const CONSENT_UNKNOWN = 'unknown';
    public const CONSENT_GRANTED = 'granted';
    public const CONSENT_MISSING = 'missing';

    protected $table = 'm365_tenant_states';

    protected $fillable = [
        'client_id', 'tenant_id', 'consent_status', 'consent_checked_at', 'consent_granted_at', 'last_error_reason',
        'last_error', 'retry_after', 'last_attempt_at', 'last_success_at',
    ];

    protected $casts = [
        'consent_checked_at' => 'datetime', 'consent_granted_at' => 'datetime',
        'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime', 'retry_after' => 'integer',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
