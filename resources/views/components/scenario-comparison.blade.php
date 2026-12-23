@props(['project'])

@php
    $without = $project->scenario_comparison['without_battery'] ?? null;
    $with = $project->scenario_comparison['with_battery'] ?? null;
    $money = fn ($v) => number_format($v, 0, ',', '.').' BAM';
    $rows = [
        'Investicija' => fn ($s) => $money($s['total_investment_bam']),
        'Samopotrošnja' => fn ($s) => round($s['self_consumption_percent']).' %',
        'Pokrivenost potrošnje' => fn ($s) => round($s['self_sufficiency_percent']).' %',
        'Ušteda u 1. godini' => fn ($s) => $money($s['annual_savings_year1_bam']),
        'Period povrata' => fn ($s) => $s['simple_payback_years'] ? $s['simple_payback_years'].' god.' : 'preko 25 god.',
        'NPV (25 god.)' => fn ($s) => $money($s['npv_25y_bam']),
    ];
@endphp

@if($without)
    <div class="card rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h3 class="h6 fw-bold mb-3">Bez baterije i sa baterijom</h3>
            <div class="table-responsive">
                <table class="table table-sm small mb-2">
                    <thead>
                        <tr><th></th><th class="text-end">Bez baterije</th><th class="text-end">Sa baterijom</th></tr>
                    </thead>
                    <tbody>
                        @foreach($rows as $label => $format)
                            <tr>
                                <td>{{ $label }}</td>
                                <td class="text-end fw-semibold">{{ $format($without) }}</td>
                                <td class="text-end fw-semibold">{{ $with ? $format($with) : '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="text-muted small">
                @if($with) Baterija: {{ $with['battery'] }}, pretpostavljena zamjena svakih {{ $with['battery_lifetime_years'] }} god. @endif
                {{ $project->self_consumption_source === 'manual' ? 'Samopotrošnja bez baterije je ručno unesena.' : 'Satna simulacija: PVGIS proizvodnja i pretpostavljeni profil potrošnje domaćinstva.' }}
            </div>
        </div>
    </div>
@else
    <div class="alert alert-warning small">
        Ovaj proračun je napravljen starom, grubom procjenom samopotrošnje i vjerovatno je previše optimističan. Ponovo ga izračunajte.
    </div>
@endif
