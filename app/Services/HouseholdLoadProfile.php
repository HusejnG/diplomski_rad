<?php

namespace App\Services;

/**
 * Pretpostavljeni satni profil potrošnje domaćinstva.
 *
 * Ovo je POJEDNOSTAVLJEN, ilustrativan profil (jutarnji i večernji vrh, nešto
 * veća potrošnja zimi), a ne izmjereni niti standardizovani profil (npr. BDEW
 * H0). Pravi profil zavisi od navika i uređaja (električno grijanje, bojler,
 * klima) i najbolje ga je zamijeniti podacima sa pametnog brojila.
 *
 * Gladak prosječni profil nema kratke vršne skokove stvarne potrošnje, pa
 * simulacija po satima blago precjenjuje samopotrošnju.
 */
class HouseholdLoadProfile
{
    // Relativna potrošnja po satu lokalnog vremena (0-23).
    public const HOURLY_WEIGHTS = [
        2.2, 1.9, 1.8, 1.8, 1.9, 2.5, 4.2, 5.4, 4.8, 3.8, 3.5, 3.6,
        4.0, 3.9, 3.5, 3.6, 4.4, 5.7, 7.0, 7.4, 7.1, 6.3, 4.8, 3.2,
    ];

    // Relativna potrošnja po mjesecu (1-12).
    public const MONTHLY_WEIGHTS = [
        1 => 1.20, 2 => 1.15, 3 => 1.05, 4 => 0.95, 5 => 0.90, 6 => 0.88,
        7 => 0.90, 8 => 0.90, 9 => 0.90, 10 => 0.98, 11 => 1.07, 12 => 1.17,
    ];

    /**
     * Raspoređuje godišnju potrošnju na zadate sate. Zbir svake kalendarske
     * godine (prema UTC vremenu serije) jednak je godišnjoj potrošnji.
     *
     * @param  array<int, string>  $utcTimes  vremena u PVGIS formatu "Ymd:Hi"
     * @return array<int, float> potrošnja u kWh za svaki sat
     */
    public function hourlyLoad(array $utcTimes, float $annualConsumptionKwh, string $timezone = 'Europe/Sarajevo'): array
    {
        $utc = new \DateTimeZone('UTC');
        $local = new \DateTimeZone($timezone);

        $weights = [];
        $yearTotals = [];

        foreach ($utcTimes as $i => $time) {
            $moment = \DateTimeImmutable::createFromFormat('Ymd:Hi', $time, $utc)->setTimezone($local);
            $weights[$i] = self::HOURLY_WEIGHTS[(int) $moment->format('G')]
                * self::MONTHLY_WEIGHTS[(int) $moment->format('n')];

            $year = substr($time, 0, 4);
            $yearTotals[$year] = ($yearTotals[$year] ?? 0) + $weights[$i];
        }

        $load = [];

        foreach ($utcTimes as $i => $time) {
            $load[$i] = $annualConsumptionKwh * $weights[$i] / $yearTotals[substr($time, 0, 4)];
        }

        return $load;
    }
}
