<?php

namespace App\Models;

use App\Support\DashboardCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property \Illuminate\Support\Carbon $tanggal
 * @property int $nominal
 * @property string $status
 * @property string|null $rejection_reason
 * @property string|null $verified_by_name
 * @property \Illuminate\Support\Carbon|null $verified_at
 */
class Transaction extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_DISETUJUI = 'disetujui';

    public const STATUS_DITOLAK = 'ditolak';

    protected static function booted(): void
    {
        static::saved(fn () => DashboardCache::flush());
        static::deleted(fn () => DashboardCache::flush());
        static::restored(fn () => DashboardCache::flush());
        static::forceDeleted(fn () => DashboardCache::flush());
    }

    protected $fillable = [
        'tanggal',
        'category_id',
        'budget_stage_id',
        'nominal',
        'penerima',
        'keterangan',
        'jenis',
        'status',
        'verified_by',
        'verified_by_name',
        'verified_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'nominal' => 'integer',
            'tanggal' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function budgetStage(): BelongsTo
    {
        return $this->belongsTo(BudgetStage::class, 'budget_stage_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_DISETUJUI);
    }

    public function scopeCommitted(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_DISETUJUI]);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_DISETUJUI;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_DITOLAK;
    }
}
