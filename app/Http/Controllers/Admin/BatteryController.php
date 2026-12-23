<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Battery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BatteryController extends Controller
{
    public function index()
    {
        $batteries = Battery::orderBy('manufacturer')->orderBy('usable_capacity_kwh')->get();

        return view('admin.batteries.index', compact('batteries'));
    }

    public function create()
    {
        return view('admin.batteries.form', ['battery' => new Battery]);
    }

    public function store(Request $request)
    {
        Battery::create($this->validated($request));

        return redirect()->route('admin.batteries.index')->with('success', 'Baterija je dodana u katalog.');
    }

    public function edit(Battery $battery)
    {
        return view('admin.batteries.form', compact('battery'));
    }

    public function update(Request $request, Battery $battery)
    {
        $battery->update($this->validated($request));

        return redirect()->route('admin.batteries.index')->with('success', 'Baterija je ažurirana.');
    }

    public function destroy(Battery $battery)
    {
        $battery->delete();

        return redirect()->route('admin.batteries.index')->with('success', 'Baterija je uklonjena iz kataloga.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'manufacturer' => ['required', 'string', 'max:255'],
            'model' => ['required', 'string', 'max:255'],
            'voltage_class' => ['required', Rule::in(array_keys(Battery::VOLTAGE_CLASSES))],
            'capacity_kwh' => ['required', 'numeric', 'min:0.5', 'max:1000'],
            'usable_capacity_kwh' => ['required', 'numeric', 'min:0.5', 'lte:capacity_kwh'],
            'max_charge_kw' => ['required', 'numeric', 'min:0.1', 'max:1000'],
            'max_discharge_kw' => ['required', 'numeric', 'min:0.1', 'max:1000'],
            'cycle_life' => ['required', 'integer', 'min:100', 'max:100000'],
            'round_trip_efficiency_percent' => ['required', 'numeric', 'min:50', 'max:100'],
            'price_bam' => ['required', 'numeric', 'min:1', 'max:500000'],
            'warranty_years' => ['required', 'integer', 'min:1', 'max:30'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
