<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class RecurringTransaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'budget_id',
        'account_id',
        'to_account_id',
        'categories',
        'payee_id',
        'amount',
        'type',
        'frequency',
        'next_date',
        'due_day',
        'end_date',
        'end_after_count',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $recurring) {
            $recurring->due_day ??= $recurring->next_date?->day;
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'categories' => 'array',
            'next_date' => 'date',
            'due_day' => 'integer',
            'end_date' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'recurring_id');
    }

    /**
     * The due date after next_date. Monthly and yearly items aim for due_day, using the
     * last day of shorter months, so a 31st item goes Jan 31 → Feb 28 → Mar 31.
     */
    public function dateAfterNext(): Carbon
    {
        $next = $this->next_date->copy();

        return match ($this->frequency) {
            'daily' => $next->addDay(),
            'weekly' => $next->addWeek(),
            'biweekly' => $next->addWeeks(2),
            'monthly' => $this->onDueDay($next->addMonthNoOverflow()),
            'yearly' => $this->onDueDay($next->addYearNoOverflow()),
        };
    }

    private function onDueDay(Carbon $date): Carbon
    {
        return $date->day(min($this->due_day ?? $this->next_date->day, $date->daysInMonth));
    }

    public function isSplit(): bool
    {
        return is_array($this->categories) && count($this->categories) > 1;
    }

    public function primaryCategoryId(): ?int
    {
        if (!is_array($this->categories) || empty($this->categories)) {
            return null;
        }

        return $this->categories[0]['category_id'] ?? null;
    }
}
