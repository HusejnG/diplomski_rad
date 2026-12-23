<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Battery>
 */
class BatteryFactory extends Factory
{
    public function definition(): array
    {
        $capacity = fake()->randomElement([5, 7.5, 10]);

        return [
            'manufacturer' => fake()->company(),
            'model' => strtoupper(fake()->bothify('BAT-##??')),
            'voltage_class' => 'lv',
            'capacity_kwh' => $capacity,
            'usable_capacity_kwh' => $capacity * 0.95,
            'max_charge_kw' => $capacity / 2,
            'max_discharge_kw' => $capacity / 2,
            'cycle_life' => 6000,
            'round_trip_efficiency_percent' => 92,
            'price_bam' => $capacity * 700,
            'warranty_years' => 10,
            'is_active' => true,
        ];
    }
}
