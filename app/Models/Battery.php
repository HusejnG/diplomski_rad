<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Baterija (kućni spremnik energije) iz internog kataloga opreme.
 */
class Battery extends Model
{
    use HasFactory;

    public const VOLTAGE_CLASSES = [
        'lv' => 'Niskonaponska (48 V)',
        'hv' => 'Visokonaponska',
    ];

    protected $fillable = [
        'manufacturer',
        'model',
        'voltage_class',
        'capacity_kwh',
        'usable_capacity_kwh',
        'max_charge_kw',
        'max_discharge_kw',
        'cycle_life',
        'round_trip_efficiency_percent',
        'price_bam',
        'warranty_years',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'capacity_kwh' => 'float',
            'usable_capacity_kwh' => 'float',
            'max_charge_kw' => 'float',
            'max_discharge_kw' => 'float',
            'round_trip_efficiency_percent' => 'float',
            'price_bam' => 'float',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function getLabelAttribute(): string
    {
        return "{$this->manufacturer} {$this->model} ({$this->usable_capacity_kwh} kWh)";
    }
}
