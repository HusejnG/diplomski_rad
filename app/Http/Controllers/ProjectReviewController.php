<?php

namespace App\Http\Controllers;

use App\Models\Battery;
use App\Models\Inverter;
use App\Models\Panel;
use App\Models\SolarProject;
use App\Services\ProjectCalculationService;
use App\Services\SystemDesignService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * Radni prostor projektanta (i admina): pregled pristiglih narudžbi,
 * preuzimanje u obradu, po potrebi prilagođavanje predloženog sistema,
 * odobravanje/odbijanje i zakazivanje ugradnje.
 */
class ProjectReviewController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        $queue = SolarProject::with(['user'])
            ->where('status', SolarProject::STATUS_SUBMITTED)
            ->latest('submitted_at')
            ->get();

        $myProjectsQuery = SolarProject::with(['user'])->whereIn('status', [
            SolarProject::STATUS_UNDER_REVIEW,
            SolarProject::STATUS_APPROVED,
            SolarProject::STATUS_SCHEDULED,
        ]);

        if (! $user->isAdmin()) {
            $myProjectsQuery->where('designer_id', $user->id);
        }

        $myProjects = $myProjectsQuery->latest('reviewed_at')->get();

        $completed = SolarProject::with(['user'])
            ->whereIn('status', [SolarProject::STATUS_COMPLETED, SolarProject::STATUS_REJECTED])
            ->when(! $user->isAdmin(), fn ($q) => $q->where('designer_id', $user->id))
            ->latest('updated_at')
            ->limit(20)
            ->get();

        return view('review.index', compact('queue', 'myProjects', 'completed'));
    }

    public function show(SolarProject $project)
    {
        $this->authorizeReviewer($project, allowUnclaimedSubmission: true);
        $project->load(['panel', 'inverter', 'battery', 'user', 'statusChanges.user']);

        return view('review.show', [
            'project' => $project,
            'panels' => Panel::active()->orderBy('power_w')->get(),
            'inverters' => Inverter::active()->orderBy('rated_power_kw')->get(),
            'batteries' => Battery::active()->orderBy('usable_capacity_kwh')->get(),
        ]);
    }

    public function claim(SolarProject $project)
    {
        if ($project->status !== SolarProject::STATUS_SUBMITTED) {
            return back()->with('error', 'Ovaj zahtjev je već preuzet.');
        }

        $project->transitionTo(SolarProject::STATUS_UNDER_REVIEW, [
            'designer_id' => Auth::id(),
            'reviewed_at' => now(),
        ]);

        return redirect()->route('review.show', $project)->with('success', 'Preuzeli ste zahtjev u obradu.');
    }

    /**
     * Projektant može ručno prilagoditi predloženu opremu (npr. drugi panel,
     * invertor ili bateriju, drugačiji broj komada) prije odobravanja.
     * Proizvodnja, simulacija i finansijski rezultati se ponovo izračunavaju.
     */
    public function updateDesign(
        Request $request,
        SolarProject $project,
        SystemDesignService $designService,
        ProjectCalculationService $calculationService,
    ) {
        $this->authorizeReviewer($project);

        if ($project->status !== SolarProject::STATUS_UNDER_REVIEW) {
            return back()->with('error', 'Sistem se može prilagoditi samo dok je projekat u obradi (prije odobravanja).');
        }

        $data = $request->validate([
            'panel_id' => ['required', 'exists:panels,id'],
            'panel_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'inverter_id' => ['required', 'exists:inverters,id'],
            'inverter_quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'battery_id' => ['nullable', 'exists:batteries,id'],
            'electricity_price_bam_kwh' => ['required', 'numeric', 'min:0.01', 'max:2'],
            // Prazno = izračunati satnom simulacijom.
            'self_consumption_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'installation_cost_bam' => ['required', 'numeric', 'min:0'],
            'designer_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $panel = Panel::findOrFail($data['panel_id']);
        $inverter = Inverter::findOrFail($data['inverter_id']);
        $battery = isset($data['battery_id']) ? Battery::findOrFail($data['battery_id']) : null;

        if ($battery && ($inverter->type !== 'hibridni' || $inverter->battery_voltage !== $battery->voltage_class)) {
            return back()->withInput()->with('error', 'Odabrana baterija traži hibridni invertor iste naponske klase.');
        }

        $systemPowerKwp = round(($data['panel_quantity'] * $panel->power_w) / 1000, 3);
        $consumption = (float) $project->avg_monthly_consumption_kwh;
        $installation = (float) $data['installation_cost_bam'];
        $batteryWork = SystemDesignService::BATTERY_INSTALLATION_COST_BAM;

        $chosen = [
            'inverter' => $inverter,
            'inverter_quantity' => (int) $data['inverter_quantity'],
            'battery' => $battery,
            'installation_cost_bam' => $installation,
        ];

        try {
            // Drugi scenario (za poređenje) sistem sastavlja sam.
            if ($battery) {
                [$otherInverter, $otherQuantity] = $designService->pickInverter($systemPowerKwp);
                $without = [
                    'inverter' => $otherInverter,
                    'inverter_quantity' => $otherQuantity,
                    'battery' => null,
                    'installation_cost_bam' => max(0, $installation - $batteryWork),
                ];
                $with = $chosen;
            } else {
                $without = $chosen;
                $auto = $designService->pickBatterySetup($systemPowerKwp, $consumption);
                $with = $auto ? $auto + ['installation_cost_bam' => $installation + $batteryWork] : null;
            }

            $result = $calculationService->evaluate(
                site: [
                    'latitude' => (float) $project->latitude,
                    'longitude' => (float) $project->longitude,
                    'tilt_deg' => (float) $project->tilt_deg,
                    'azimuth_deg' => (float) $project->azimuth_deg,
                    'mounting_place' => $project->mounting_place,
                    'shading' => $project->shading,
                ],
                systemPowerKwp: $systemPowerKwp,
                panelCostBam: $data['panel_quantity'] * $panel->price_bam,
                avgMonthlyConsumptionKwh: $consumption,
                electricityPriceBamKwh: (float) $data['electricity_price_bam_kwh'],
                manualSelfConsumptionPercent: isset($data['self_consumption_percent'])
                    ? (float) $data['self_consumption_percent'] : null,
                withoutBattery: $without,
                withBattery: $with,
                includeBattery: $battery !== null,
            );
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        // Ručni unos se odnosi na sistem bez baterije - pamti se ta vrijednost,
        // da se pri sljedećem snimanju dobitak baterije ne bi dodao dvaput.
        $project->update(array_merge($calculationService->resultAttributes($result), [
            'panel_id' => $panel->id,
            'panel_quantity' => $data['panel_quantity'],
            'system_power_kwp' => $systemPowerKwp,
            'designer_notes' => $data['designer_notes'] ?? $project->designer_notes,
        ]));

        return redirect()->route('review.show', $project)->with('success', 'Sistem je prilagođen i ponovo izračunat.');
    }

    public function approve(Request $request, SolarProject $project)
    {
        $this->authorizeReviewer($project);

        try {
            $project->transitionTo(SolarProject::STATUS_APPROVED, [
                'designer_notes' => $request->input('designer_notes', $project->designer_notes),
            ], note: $request->input('designer_notes'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('review.show', $project)->with('success', 'Projekat je odobren.');
    }

    public function reject(Request $request, SolarProject $project)
    {
        $this->authorizeReviewer($project);

        $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        try {
            $project->transitionTo(SolarProject::STATUS_REJECTED, [
                'designer_notes' => $request->input('reason'),
            ], note: $request->input('reason'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('review.index')->with('success', 'Zahtjev je odbijen.');
    }

    public function schedule(Request $request, SolarProject $project)
    {
        $this->authorizeReviewer($project);

        $request->validate(['installation_scheduled_at' => ['required', 'date', 'after_or_equal:today']]);

        try {
            $project->transitionTo(SolarProject::STATUS_SCHEDULED, [
                'installation_scheduled_at' => $request->input('installation_scheduled_at'),
            ]);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('review.show', $project)->with('success', 'Ugradnja je zakazana i kupac je obaviješten emailom.');
    }

    public function complete(SolarProject $project)
    {
        $this->authorizeReviewer($project);

        try {
            $project->transitionTo(SolarProject::STATUS_COMPLETED, [
                'completed_at' => now(),
            ]);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('review.index')->with('success', 'Projekat je označen kao završen.');
    }

    /**
     * Admin smije sve. Projektant radi samo na projektima koje je sam preuzeo;
     * nepreuzetu narudžbu iz reda čekanja smije samo pogledati (da bi odlučio
     * hoće li je preuzeti).
     */
    private function authorizeReviewer(SolarProject $project, bool $allowUnclaimedSubmission = false): void
    {
        $user = Auth::user();

        if ($user->isAdmin()) {
            return;
        }

        if (! $user->isDesigner()) {
            abort(403);
        }

        if ($project->designer_id === $user->id) {
            return;
        }

        if ($allowUnclaimedSubmission
            && $project->designer_id === null
            && $project->status === SolarProject::STATUS_SUBMITTED) {
            return;
        }

        abort(403);
    }
}
