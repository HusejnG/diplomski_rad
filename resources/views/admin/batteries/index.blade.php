<x-app-layout>
    <x-slot name="header">
        <div class="d-flex justify-content-between align-items-center">
            <h2 class="h3 fw-bold mb-0" style="color:#1B512D;">Katalog baterija</h2>
            <a href="{{ route('admin.batteries.create') }}" class="btn btn-primary rounded-pill"><i class="bi bi-plus-lg me-1"></i> Dodaj bateriju</a>
        </div>
    </x-slot>

    <div class="container py-4">
        <div class="table-responsive bg-white rounded-4 shadow-sm">
            <table class="table align-middle mb-0">
                <thead>
                    <tr><th>Proizvođač / model</th><th>Klasa</th><th>Iskoristivo</th><th>Punjenje / pražnjenje</th><th>Ciklusi</th><th>Cijena</th><th>Aktivna</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach($batteries as $battery)
                        <tr>
                            <td>{{ $battery->manufacturer }} {{ $battery->model }}</td>
                            <td>{{ strtoupper($battery->voltage_class) }}</td>
                            <td>{{ $battery->usable_capacity_kwh }} kWh</td>
                            <td>{{ $battery->max_charge_kw }} / {{ $battery->max_discharge_kw }} kW</td>
                            <td>{{ $battery->cycle_life }}</td>
                            <td>{{ number_format($battery->price_bam, 2, ',', '.') }} BAM</td>
                            <td>@if($battery->is_active) <span class="badge text-bg-success">Da</span> @else <span class="badge text-bg-secondary">Ne</span> @endif</td>
                            <td class="text-end">
                                <a href="{{ route('admin.batteries.edit', $battery) }}" class="btn btn-sm btn-outline-primary rounded-pill">Uredi</a>
                                <form method="POST" action="{{ route('admin.batteries.destroy', $battery) }}" class="d-inline" onsubmit="return confirm('Obrisati ovu bateriju?')">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger rounded-pill">Obriši</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</x-app-layout>
