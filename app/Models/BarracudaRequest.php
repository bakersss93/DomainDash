<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarracudaRequest extends Model
{
    public const TYPES = [
        'release' => 'Release a quarantined message',
        'report-suspicious' => 'Report a suspicious email',
        'allowblock' => 'Allow or block a sender',
        'policy' => 'Change filter policy',
    ];

    protected $fillable = ['client_id', 'user_id', 'type', 'summary', 'halo_ticket_id'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
