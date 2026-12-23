<x-app-layout>
    <x-slot name="header">
        <h2 class="h3 fw-bold mb-0" style="color:#1B512D;">{{ $battery->exists ? 'Uredi bateriju' : 'Nova baterija' }}</h2>
    </x-slot>

    <div class="container py-4">
        <div class="card rounded-4 shadow-sm" style="max-width: 720px;">
            <div class="card-body p-4">
                @if($errors->any())
                    <div class="alert alert-danger small">{{ implode(' ', $errors->all()) }}</div>
                @endif
                <form method="POST" action="{{ $battery->exists ? route('admin.batteries.update', $battery) : route('admin.batteries.store') }}">
                    @csrf
                    @if($battery->exists) @method('PUT') @endif

                    <div class="row g-3">
                        <div class="col-md-6">
                            <x-input-label value="Proizvođač" />
                            <x-text-input name="manufacturer" class="mt-1 w-100" value="{{ old('manufacturer', $battery->manufacturer) }}" required />
                        </div>
                        <div class="col-md-6">
                            <x-input-label value="Model" />
                            <x-text-input name="model" class="mt-1 w-100" value="{{ old('model', $battery->model) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Kapacitet (kWh)" />
                            <x-text-input type="number" step="0.01" name="capacity_kwh" class="mt-1 w-100" value="{{ old('capacity_kwh', $battery->capacity_kwh) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Iskoristivi kapacitet (kWh)" />
                            <x-text-input type="number" step="0.01" name="usable_capacity_kwh" class="mt-1 w-100" value="{{ old('usable_capacity_kwh', $battery->usable_capacity_kwh) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Maks. punjenje (kW)" />
                            <x-text-input type="number" step="0.01" name="max_charge_kw" class="mt-1 w-100" value="{{ old('max_charge_kw', $battery->max_charge_kw) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Maks. pražnjenje (kW)" />
                            <x-text-input type="number" step="0.01" name="max_discharge_kw" class="mt-1 w-100" value="{{ old('max_discharge_kw', $battery->max_discharge_kw) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Broj ciklusa" />
                            <x-text-input type="number" step="1" name="cycle_life" class="mt-1 w-100" value="{{ old('cycle_life', $battery->cycle_life) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Efikasnost ciklusa (%)" />
                            <x-text-input type="number" step="0.1" name="round_trip_efficiency_percent" class="mt-1 w-100" value="{{ old('round_trip_efficiency_percent', $battery->round_trip_efficiency_percent) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Cijena (BAM)" />
                            <x-text-input type="number" step="0.01" name="price_bam" class="mt-1 w-100" value="{{ old('price_bam', $battery->price_bam) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Garancija (god.)" />
                            <x-text-input type="number" step="1" name="warranty_years" class="mt-1 w-100" value="{{ old('warranty_years', $battery->warranty_years) }}" required />
                        </div>
                        <div class="col-md-4">
                            <x-input-label value="Naponska klasa" />
                            <select name="voltage_class" class="form-select mt-1">
                                @foreach(\App\Models\Battery::VOLTAGE_CLASSES as $val => $label)
                                    <option value="{{ $val }}" {{ old('voltage_class', $battery->voltage_class ?? 'lv') === $val ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <div class="form-check">
                                <input type="checkbox" class="form-check-input" id="is_active" name="is_active" value="1" {{ old('is_active', $battery->is_active ?? true) ? 'checked' : '' }}>
                                <label class="form-check-label" for="is_active">Aktivna u katalogu</label>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4">
                        <button class="btn btn-primary rounded-pill" type="submit">Sačuvaj</button>
                        <a href="{{ route('admin.batteries.index') }}" class="btn btn-outline-secondary rounded-pill">Otkaži</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
