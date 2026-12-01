<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Staff-only: a client's Microsoft SKU linked to one HaloPSA recurring invoice line (billed quantity comparison). */
class M365BillingLink extends Model
{
    protected $table = 'm365_billing_links';

    protected $fillable = [
        'client_id', 'sku_id', 'halo_recurring_invoice_id', 'halo_recurring_invoice_name', 'halo_line_id', 'halo_line_label',
        'billed_quantity', 'billed_synced_at', 'billing_error', 'last_pushed_at',
    ];

    protected $casts = ['billed_quantity' => 'integer', 'billed_synced_at' => 'datetime', 'last_pushed_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
