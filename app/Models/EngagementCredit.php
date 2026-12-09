<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;


class EngagementCredit extends Model
{
    protected $table = 'engagements_credits';

    protected $fillable = [
        'ventilation_credit_id',
        'payroll_period_id',
        'montant',
    ];

    protected $casts = [
        'montant' => 'decimal:2',
    ];

    public function ventilation(): BelongsTo
    {
        return $this->belongsTo(
            VentilationCredit::class,
            'ventilation_credit_id'
        );
    }

    public function periode(): BelongsTo
    {
        return $this->belongsTo(
            PayrollPeriod::class,
            'payroll_period_id'
        );
    }
}