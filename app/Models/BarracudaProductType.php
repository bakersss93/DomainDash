<?php

namespace App\Models;

use App\Services\Barracuda\BarracudaProductTypes;
use Illuminate\Database\Eloquent\Model;

/** One Barracuda product code and how DomainDash shows it (name, category, switch, billing hint). See BarracudaProductTypes. */
class BarracudaProductType extends Model
{
    public const SEEDED = 'seeded';
    public const DISCOVERED = 'discovered';
    public const MANUAL = 'manual';

    /** Valid codes for a code an administrator types (codes the API returns are stored as returned). */
    public const CODE_PATTERN = '/^[A-Z0-9_]{1,40}$/';

    protected $fillable = ['code', 'name', 'category', 'enabled', 'billing_hint', 'notes', 'sort_order', 'source', 'reviewed_at'];

    protected $casts = ['enabled' => 'boolean', 'sort_order' => 'integer', 'reviewed_at' => 'datetime'];

    protected static function booted(): void
    {
        $forget = fn () => app(BarracudaProductTypes::class)->forget();
        static::saved($forget);
        static::deleted($forget);
    }

    /** A code the sync found that no administrator has looked at yet. */
    public function isNew(): bool
    {
        return $this->source === self::DISCOVERED && $this->reviewed_at === null;
    }
}
