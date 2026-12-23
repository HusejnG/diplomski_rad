<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Satna energetska simulacija: preklapanje proizvodnje i potrošnje, sa ili
 * bez baterije.
 *
 * Svakog sata proizvodnja prvo pokriva potrošnju; višak puni bateriju (do
 * kapaciteta i maksimalne snage punjenja), a ostatak ide u mrežu. Manjak se
 * prvo pokriva iz baterije, a ostatak iz mreže. Baterija se puni isključivo
 * iz panela. Gubici punjenja i pražnjenja dijele ukupnu efikasnost ciklusa
 * na dva jednaka dijela.
 */
class EnergySimulationService
{
    /**
     * @param  array<int, float>  $production  kWh po satu
     * @param  array<int, float>  $load  kWh po satu
     * @param  ?array{usable_kwh: float, max_charge_kw: float, max_discharge_kw: float, efficiency: float}  $battery
     * @param  float  $years  broj godina koje serija pokriva (rezultati su godišnji prosjek)
     * @return array{
     *   production_kwh: float, consumption_kwh: float, delivered_kwh: float, export_kwh: float,
     *   import_kwh: float, losses_kwh: float, self_consumption_percent: float,
     *   export_percent: float, self_sufficiency_percent: float, battery_cycles_per_year: float
     * }
     */
    public function simulate(array $production, array $load, ?array $battery = null, float $years = 1.0): array
    {
        if (count($production) !== count($load) || $years <= 0) {
            throw new InvalidArgumentException('Serije proizvodnje i potrošnje moraju biti iste dužine.');
        }

        $capacity = $battery['usable_kwh'] ?? 0.0;
        $oneWay = $battery ? sqrt($battery['efficiency']) : 1.0;
        $stored = 0.0;

        $produced = $consumed = $direct = $charged = $discharged = $exported = $imported = $drawn = 0.0;

        foreach ($production as $i => $pv) {
            $demand = $load[$i];
            $now = min($pv, $demand);
            $surplus = $pv - $now;
            $deficit = $demand - $now;

            if ($capacity > 0) {
                if ($surplus > 0) {
                    // Snaga u kW tokom jednog sata = energija u kWh.
                    $in = min($surplus, $battery['max_charge_kw'], ($capacity - $stored) / $oneWay);
                    $stored += $in * $oneWay;
                    $surplus -= $in;
                    $charged += $in;
                }

                if ($deficit > 0) {
                    $out = min($deficit, $battery['max_discharge_kw'], $stored * $oneWay);
                    $stored -= $out / $oneWay;
                    $drawn += $out / $oneWay;
                    $deficit -= $out;
                    $discharged += $out;
                }
            }

            $produced += $pv;
            $consumed += $demand;
            $direct += $now;
            $exported += $surplus;
            $imported += $deficit;
        }

        // "Isporučeno" = proizvedena energija koja je zaista pokrila potrošnju.
        $delivered = $direct + $discharged;
        // Gubici u bateriji (energija koja na kraju serije ostane uskladištena nije gubitak).
        $losses = max(0.0, $charged - $discharged - $stored);

        $share = fn (float $part, float $whole) => $whole > 0 ? round($part / $whole * 100, 2) : 0.0;

        return [
            'production_kwh' => round($produced / $years, 2),
            'consumption_kwh' => round($consumed / $years, 2),
            'delivered_kwh' => round($delivered / $years, 2),
            'export_kwh' => round($exported / $years, 2),
            'import_kwh' => round($imported / $years, 2),
            'losses_kwh' => round($losses / $years, 2),
            'self_consumption_percent' => $share($delivered, $produced),
            'export_percent' => $share($exported, $produced),
            'self_sufficiency_percent' => $share($delivered, $consumed),
            'battery_cycles_per_year' => $capacity > 0 ? round($drawn / $capacity / $years, 1) : 0.0,
        ];
    }
}
