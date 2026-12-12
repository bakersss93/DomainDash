<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarracudaAlert extends Model
{
    public const SEVERITIES = ['Critical', 'High', 'Medium', 'Low', 'Unknown'];

    protected $fillable = ['barracuda_account_id', 'alert_time', 'type', 'severity', 'category', 'status', 'description', 'source', 'link', 'synced_at'];

    protected $casts = ['alert_time' => 'datetime', 'synced_at' => 'datetime'];

    public function variant(): string
    {
        return match ($this->severity) {
            'Critical', 'High' => 'danger',
            'Medium' => 'warning',
            'Low' => 'info',
            default => 'neutral',
        };
    }

    /** A deep link is only rendered when it is still an https *.barracudanetworks.com URL. */
    public function safeLink(): ?string
    {
        return \App\Services\Barracuda\BarracudaUrl::safeLink($this->link);
    }
}
