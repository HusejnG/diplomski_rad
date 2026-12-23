<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

trait FakesPvgis
{
    /**
     * Lažni PVGIS: PVcalc vraća 380 kWh svaki mjesec, a seriescalc jednu godinu
     * sa istim sinusnim danom (proizvodnja između 05 i 17 h UTC).
     */
    protected function fakePvgis(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/seriescalc')) {
                $rows = [];
                $day = new \DateTimeImmutable('2019-01-01 00:10', new \DateTimeZone('UTC'));

                for ($h = 0; $h < 8760; $h++) {
                    $moment = $day->modify("+{$h} hours");
                    $hour = (int) $moment->format('G');
                    $power = $hour > 5 && $hour < 17 ? 600 * sin(($hour - 5) / 12 * M_PI) : 0;
                    $rows[] = ['time' => $moment->format('Ymd:Hi'), 'P' => round($power, 2)];
                }

                return Http::response(['outputs' => ['hourly' => $rows]], 200);
            }

            return Http::response([
                'outputs' => ['monthly' => ['fixed' => collect(range(1, 12))->map(fn ($m) => [
                    'month' => $m, 'E_d' => 12.5, 'E_m' => 380.0, 'H(i)_d' => 4.2,
                ])->all()]],
            ], 200);
        });
    }
}
