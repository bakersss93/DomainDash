<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarracudaReport extends Model
{
    public const LABELS = ['ValueReport' => 'Value report', 'AiRiskReport' => 'AI risk report'];

    protected $fillable = ['barracuda_account_id', 'report', 'date_range', 'title', 'widgets', 'synced_at'];

    protected $casts = ['widgets' => 'array', 'synced_at' => 'datetime'];

    public function label(): string
    {
        return self::LABELS[$this->report] ?? $this->report;
    }
}
