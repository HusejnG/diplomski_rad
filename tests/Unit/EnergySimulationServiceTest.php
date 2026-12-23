<?php

namespace Tests\Unit;

use App\Services\EnergySimulationService;
use App\Services\HouseholdLoadProfile;
use PHPUnit\Framework\TestCase;

class EnergySimulationServiceTest extends TestCase
{
    private function battery(array $overrides = []): array
    {
        return array_merge(['usable_kwh' => 10.0, 'max_charge_kw' => 10.0, 'max_discharge_kw' => 10.0, 'efficiency' => 1.0], $overrides);
    }

    private function simulate(array $production, array $load, ?array $battery = null): array
    {
        return (new EnergySimulationService)->simulate($production, $load, $battery);
    }

    public function test_without_a_battery_only_the_overlap_is_self_consumed(): void
    {
        $result = $this->simulate([4.0, 0.0], [1.0, 3.0]);

        $this->assertEqualsWithDelta(1.0, $result['delivered_kwh'], 0.001);
        $this->assertEqualsWithDelta(3.0, $result['export_kwh'], 0.001);
        $this->assertEqualsWithDelta(3.0, $result['import_kwh'], 0.001);
        $this->assertEqualsWithDelta(25.0, $result['self_consumption_percent'], 0.001);
        $this->assertEqualsWithDelta(25.0, $result['self_sufficiency_percent'], 0.001);
    }

    public function test_a_battery_moves_the_surplus_to_the_deficit(): void
    {
        $result = $this->simulate([4.0, 0.0], [1.0, 3.0], $this->battery());

        $this->assertEqualsWithDelta(4.0, $result['delivered_kwh'], 0.001);
        $this->assertEqualsWithDelta(0.0, $result['export_kwh'], 0.001);
        $this->assertEqualsWithDelta(0.0, $result['import_kwh'], 0.001);
    }

    public function test_capacity_and_power_limit_the_battery(): void
    {
        $small = $this->simulate([10.0, 0.0], [0.0, 10.0], $this->battery(['usable_kwh' => 2.0]));
        $slow = $this->simulate([10.0, 0.0], [0.0, 10.0], $this->battery(['max_charge_kw' => 3.0]));
        $slowOut = $this->simulate([10.0, 0.0], [0.0, 10.0], $this->battery(['max_discharge_kw' => 4.0]));

        $this->assertEqualsWithDelta(2.0, $small['delivered_kwh'], 0.001);
        $this->assertEqualsWithDelta(3.0, $slow['delivered_kwh'], 0.001);
        $this->assertEqualsWithDelta(4.0, $slowOut['delivered_kwh'], 0.001);
    }

    public function test_round_trip_losses_are_applied_and_energy_is_balanced(): void
    {
        $result = $this->simulate([5.0, 0.0], [0.0, 10.0], $this->battery(['efficiency' => 0.81]));

        $this->assertEqualsWithDelta(4.05, $result['delivered_kwh'], 0.001);
        $this->assertEqualsWithDelta(0.95, $result['losses_kwh'], 0.001);
        $this->assertEqualsWithDelta(
            $result['production_kwh'],
            $result['delivered_kwh'] + $result['export_kwh'] + $result['losses_kwh'],
            0.001,
        );
    }

    public function test_the_load_profile_adds_up_to_the_annual_consumption_in_every_year(): void
    {
        $times = [];
        $moment = new \DateTimeImmutable('2019-01-01 00:10', new \DateTimeZone('UTC'));
        while ($moment->format('Y') < 2021) {
            $times[] = $moment->format('Ymd:Hi');
            $moment = $moment->modify('+1 hour');
        }

        $load = (new HouseholdLoadProfile)->hourlyLoad($times, 4200);
        $perYear = [];
        foreach ($times as $i => $time) {
            $perYear[substr($time, 0, 4)] = ($perYear[substr($time, 0, 4)] ?? 0) + $load[$i];
        }

        $this->assertEqualsWithDelta(4200, $perYear['2019'], 0.001);
        $this->assertEqualsWithDelta(4200, $perYear['2020'], 0.001);
        // 18:10 UTC je zimi 19 h po lokalnom vremenu (večernji vrh), 01:10 UTC je noć.
        $this->assertGreaterThan($load[1], $load[18]);
    }
}
