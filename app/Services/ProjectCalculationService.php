<?php

namespace App\Services;

use App\Models\Battery;
use App\Models\Inverter;
use App\Models\SolarProject;
use RuntimeException;

/**
 * Objedinjuje projektovanje sistema (SystemDesignService), procjenu
 * proizvodnje (PVGIS), satnu simulaciju potrošnje i baterije
 * (EnergySimulationService) i finansijski proračun (FinancialCalculationService)
 * u jedan rezultat koji se prikazuje korisniku i po potrebi snima kao
 * SolarProject.
 */
class ProjectCalculationService
{
    // Prosječan iskoristiv kapacitet tokom vijeka baterije (starenje).
    public const BATTERY_AVERAGE_CAPACITY_FACTOR = 0.9;

    public function __construct(
        private SystemDesignService $designService,
        private FinancialCalculationService $financialService,
        private HouseholdLoadProfile $loadProfile,
        private EnergySimulationService $simulation,
    ) {}

    /**
     * @param  array{
     *   surface_type: string, available_area_sqm: float, avg_monthly_consumption_kwh: float,
     *   latitude: float, longitude: float, tilt_deg?: ?float, azimuth_deg?: ?float,
     *   shading?: ?string, electricity_price_bam_kwh?: ?float, self_consumption_percent?: ?float,
     *   include_battery?: mixed, battery_id?: ?int
     * }  $input
     */
    public function run(array $input): array
    {
        $shading = $input['shading'] ?? 'nema';
        $consumption = (float) $input['avg_monthly_consumption_kwh'];

        $design = $this->designService->design(
            surfaceType: $input['surface_type'],
            availableAreaSqm: (float) $input['available_area_sqm'],
            avgMonthlyConsumptionKwh: $consumption,
            tiltDeg: isset($input['tilt_deg']) ? (float) $input['tilt_deg'] : null,
            azimuthDeg: isset($input['azimuth_deg']) ? (float) $input['azimuth_deg'] : null,
            shading: $shading,
        );

        $includeBattery = filter_var($input['include_battery'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $batterySetup = $this->designService->pickBatterySetup(
            $design['system_power_kwp'],
            $consumption,
            isset($input['battery_id']) ? (int) $input['battery_id'] : null,
        );

        if ($includeBattery && ! $batterySetup) {
            throw new RuntimeException('U katalogu nema baterije sa kompatibilnim hibridnim invertorom.');
        }

        $panelCost = $design['panel_quantity'] * $design['panel']->price_bam;

        $without = [
            'inverter' => $design['inverter'],
            'inverter_quantity' => $design['inverter_quantity'],
            'battery' => null,
            'installation_cost_bam' => $design['installation_cost_bam'],
        ];

        $with = $batterySetup ? [
            'inverter' => $batterySetup['inverter'],
            'inverter_quantity' => $batterySetup['inverter_quantity'],
            'battery' => $batterySetup['battery'],
            'installation_cost_bam' => $design['installation_cost_bam'] + SystemDesignService::BATTERY_INSTALLATION_COST_BAM,
        ] : null;

        $result = $this->evaluate(
            site: [
                'latitude' => (float) $input['latitude'],
                'longitude' => (float) $input['longitude'],
                'tilt_deg' => $design['tilt_deg'],
                'azimuth_deg' => $design['azimuth_deg'],
                'mounting_place' => $design['mounting_place'],
                'shading' => $shading,
            ],
            systemPowerKwp: $design['system_power_kwp'],
            panelCostBam: $panelCost,
            avgMonthlyConsumptionKwh: $consumption,
            electricityPriceBamKwh: (float) ($input['electricity_price_bam_kwh'] ?? 0.180),
            manualSelfConsumptionPercent: isset($input['self_consumption_percent'])
                ? (float) $input['self_consumption_percent'] : null,
            withoutBattery: $without,
            withBattery: $with,
            includeBattery: $includeBattery,
        );

        // Odabrani scenario određuje opremu i investiciju prikazanog sistema.
        $selected = $result['selected'];
        $result['design'] = array_merge($design, [
            'inverter' => $selected['inverter'],
            'inverter_quantity' => $selected['inverter_quantity'],
            'battery' => $selected['battery'],
            'battery_cost_bam' => $selected['battery']?->price_bam,
            'equipment_cost_bam' => $selected['equipment_cost_bam'],
            'installation_cost_bam' => $selected['installation_cost_bam'],
            'total_investment_bam' => $selected['total_investment_bam'],
        ]);

        return $result;
    }

    /**
     * Proizvodnja, simulacija i finansije za zadati sistem, u scenariju bez
     * baterije i (ako je moguć) sa baterijom. Koristi ga i projektant kada
     * ručno mijenja opremu.
     *
     * @param  array{latitude: float, longitude: float, tilt_deg: float, azimuth_deg: float, mounting_place: string, shading: string}  $site
     * @param  array{inverter: Inverter, inverter_quantity: int, battery: ?Battery, installation_cost_bam: float}  $withoutBattery
     * @param  ?array{inverter: Inverter, inverter_quantity: int, battery: Battery, installation_cost_bam: float}  $withBattery
     */
    public function evaluate(
        array $site,
        float $systemPowerKwp,
        float $panelCostBam,
        float $avgMonthlyConsumptionKwh,
        float $electricityPriceBamKwh,
        ?float $manualSelfConsumptionPercent,
        array $withoutBattery,
        ?array $withBattery,
        bool $includeBattery,
    ): array {
        $production = $this->designService->estimateProduction(
            latitude: $site['latitude'],
            longitude: $site['longitude'],
            systemPowerKwp: $systemPowerKwp,
            tiltDeg: $site['tilt_deg'],
            azimuthDeg: $site['azimuth_deg'],
            mountingPlace: $site['mounting_place'],
            shading: $site['shading'],
        );

        $hourly = $this->designService->hourlyProduction(
            latitude: $site['latitude'],
            longitude: $site['longitude'],
            tiltDeg: $site['tilt_deg'],
            azimuthDeg: $site['azimuth_deg'],
            mountingPlace: $site['mounting_place'],
            monthly: $production['monthly'],
        );

        // Mjesečno usklađivanje sa PVcalc daje satnu seriju u kWh za cijeli sistem.
        $load = $this->loadProfile->hourlyLoad($hourly['times'], $avgMonthlyConsumptionKwh * 12);

        $baseSimulation = $this->simulation->simulate($hourly['production'], $load, null, $hourly['years']);

        $scenarios = [];

        foreach (['without_battery' => $withoutBattery, 'with_battery' => $withBattery] as $key => $setup) {
            if ($setup === null) {
                $scenarios[$key] = null;

                continue;
            }

            $battery = $setup['battery'];

            $energy = $battery
                ? $this->simulation->simulate($hourly['production'], $load, [
                    'usable_kwh' => $battery->usable_capacity_kwh * self::BATTERY_AVERAGE_CAPACITY_FACTOR,
                    'max_charge_kw' => $battery->max_charge_kw,
                    'max_discharge_kw' => $battery->max_discharge_kw,
                    'efficiency' => $battery->round_trip_efficiency_percent / 100,
                ], $hourly['years'])
                : $baseSimulation;

            $scenarios[$key] = $this->financialScenario(
                $setup, $energy, $baseSimulation, $manualSelfConsumptionPercent,
                $panelCostBam, $production['annual_kwh'], $electricityPriceBamKwh,
            );
        }

        $selected = $includeBattery ? $scenarios['with_battery'] : $scenarios['without_battery'];

        return [
            'production' => $production,
            'scenarios' => $scenarios,
            'selected' => $selected,
            'include_battery' => $includeBattery,
            'financials' => $selected['financials'],
            'self_consumption_source' => $manualSelfConsumptionPercent === null ? 'simulated' : 'manual',
            'electricity_price_bam_kwh' => $electricityPriceBamKwh,
        ];
    }

    private function financialScenario(
        array $setup,
        array $energy,
        array $baseSimulation,
        ?float $manual,
        float $panelCostBam,
        float $annualProductionKwh,
        float $electricityPriceBamKwh,
    ): array {
        $battery = $setup['battery'];
        $selfConsumption = $energy['self_consumption_percent'];
        $export = $energy['export_percent'];
        $selfSufficiency = $energy['self_sufficiency_percent'];

        if ($manual !== null) {
            // Ručni unos vrijedi za sistem bez baterije; bateriji se dodaje
            // samo dobitak koji pokazuje simulacija, da poređenje ostane fer.
            $gain = $selfConsumption - $baseSimulation['self_consumption_percent'];
            $losses = $battery ? max(0, 100 - $selfConsumption - $export) : 0;
            $selfConsumption = round(min(100, max(0, $manual + $gain)), 2);
            $export = round(max(0, 100 - $selfConsumption - $losses), 2);
            $consumption = $energy['consumption_kwh'];
            $selfSufficiency = $consumption > 0
                ? round(min(100, $annualProductionKwh * $selfConsumption / $consumption), 2) : 0.0;
        }

        $inverterCost = $setup['inverter_quantity'] * $setup['inverter']->price_bam;
        $equipmentCost = round($panelCostBam + $inverterCost + ($battery?->price_bam ?? 0), 2);
        $total = round($equipmentCost + $setup['installation_cost_bam'], 2);

        $batteryLifetime = null;

        if ($battery) {
            $cycles = $energy['battery_cycles_per_year'];
            $byCycles = $cycles > 0 ? (int) floor($battery->cycle_life / $cycles) : PHP_INT_MAX;
            $batteryLifetime = max(1, min(FinancialCalculationService::BATTERY_CALENDAR_LIFE_YEARS, $byCycles));
        }

        $financials = $this->financialService->calculate(
            totalInvestmentBam: $total,
            annualProductionKwh: $annualProductionKwh,
            electricityPriceBamKwh: $electricityPriceBamKwh,
            selfConsumptionPercent: $selfConsumption,
            inverterWarrantyYears: $setup['inverter']->warranty_years,
            inverterReplacementCostBam: $inverterCost,
            exportPercent: $export,
            batteryLifetimeYears: $batteryLifetime,
            batteryReplacementCostBam: $battery?->price_bam ?? 0,
        );

        return [
            'inverter' => $setup['inverter'],
            'inverter_quantity' => $setup['inverter_quantity'],
            'battery' => $battery,
            'battery_lifetime_years' => $batteryLifetime,
            'battery_cycles_per_year' => $battery ? $energy['battery_cycles_per_year'] : null,
            'equipment_cost_bam' => $equipmentCost,
            'installation_cost_bam' => round($setup['installation_cost_bam'], 2),
            'total_investment_bam' => $total,
            'self_consumption_percent' => $financials['self_consumption_percent'],
            'self_sufficiency_percent' => $selfSufficiency,
            'financials' => $financials,
        ];
    }

    /**
     * Sažetak oba scenarija za prikaz i snimanje (bez modela i novčanog toka).
     */
    public function summariseScenarios(array $scenarios): array
    {
        return array_map(fn (?array $s) => $s === null ? null : [
            'battery' => $s['battery']?->label,
            'inverter' => $s['inverter']->label.' × '.$s['inverter_quantity'],
            'total_investment_bam' => $s['total_investment_bam'],
            'self_consumption_percent' => $s['self_consumption_percent'],
            'self_sufficiency_percent' => $s['self_sufficiency_percent'],
            'annual_savings_year1_bam' => $s['financials']['annual_savings_year1_bam'],
            'simple_payback_years' => $s['financials']['simple_payback_years'],
            'npv_25y_bam' => $s['financials']['npv_25y_bam'],
            'battery_lifetime_years' => $s['battery_lifetime_years'],
        ], $scenarios);
    }

    /**
     * Priprema atribute spremne za snimanje u SolarProject na osnovu rezultata run().
     */
    public function toProjectAttributes(array $result): array
    {
        $design = $result['design'];

        return array_merge($this->resultAttributes($result), [
            'usable_area_sqm' => $design['usable_area_sqm'],
            'tilt_deg' => $design['tilt_deg'],
            'azimuth_deg' => $design['azimuth_deg'],
            'mounting_place' => $design['mounting_place'],
            'panel_id' => $design['panel']->id,
            'panel_quantity' => $design['panel_quantity'],
            'system_power_kwp' => $design['system_power_kwp'],
            'status' => SolarProject::STATUS_CALCULATED,
        ]);
    }

    /**
     * Atributi projekta koji proizlaze iz evaluate().
     */
    public function resultAttributes(array $result): array
    {
        $selected = $result['selected'];
        $financials = $result['financials'];

        return [
            'inverter_id' => $selected['inverter']->id,
            'inverter_quantity' => $selected['inverter_quantity'],
            'include_battery' => $result['include_battery'],
            'battery_id' => $selected['battery']?->id,
            'battery_cost_bam' => $selected['battery']?->price_bam,
            'annual_production_kwh' => $result['production']['annual_kwh'],
            'monthly_production' => $result['production']['monthly'],
            'equipment_cost_bam' => $selected['equipment_cost_bam'],
            'installation_cost_bam' => $selected['installation_cost_bam'],
            'total_investment_bam' => $selected['total_investment_bam'],
            'self_consumption_percent' => $selected['self_consumption_percent'],
            'self_consumption_source' => $result['self_consumption_source'],
            'self_sufficiency_percent' => $selected['self_sufficiency_percent'],
            'annual_savings_year1_bam' => $financials['annual_savings_year1_bam'],
            'simple_payback_years' => $financials['simple_payback_years'],
            'npv_25y_bam' => $financials['npv_25y_bam'],
            'cashflow_25y' => $financials['cashflow'],
            'scenario_comparison' => $this->summariseScenarios($result['scenarios']),
            'electricity_price_bam_kwh' => $result['electricity_price_bam_kwh'],
        ];
    }
}
