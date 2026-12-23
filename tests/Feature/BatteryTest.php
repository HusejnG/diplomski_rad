<?php

namespace Tests\Feature;

use App\Models\Battery;
use App\Models\Inverter;
use App\Models\SolarProject;
use App\Models\User;
use Database\Seeders\EquipmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesPvgis;
use Tests\TestCase;

class BatteryTest extends TestCase
{
    use FakesPvgis, RefreshDatabase;

    private const INPUT = [
        'latitude' => 43.8563,
        'longitude' => 18.4131,
        'surface_type' => 'kosi_krov',
        'available_area_sqm' => 40,
        'avg_monthly_consumption_kwh' => 350,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakePvgis();
        $this->seed(EquipmentSeeder::class);
    }

    private function savedProject(User $customer, array $input = []): SolarProject
    {
        $this->actingAs($customer)->post(route('projects.store'), self::INPUT + $input + [
            'contact_name' => $customer->name, 'contact_email' => $customer->email,
        ])->assertSessionHasNoErrors();

        return SolarProject::latest('id')->firstOrFail();
    }

    public function test_the_calculator_compares_both_scenarios(): void
    {
        $response = $this->postJson(route('calculator.calculate'), self::INPUT)->assertOk();

        $without = $response->json('scenarios.without_battery');
        $with = $response->json('scenarios.with_battery');

        $this->assertSame('simulated', $response->json('self_consumption_source'));
        $this->assertGreaterThan($without['self_consumption_percent'], $with['self_consumption_percent']);
        $this->assertGreaterThan($without['total_investment_bam'], $with['total_investment_bam']);
        $this->assertGreaterThan($without['annual_savings_year1_bam'], $with['annual_savings_year1_bam']);
        $this->assertNull($without['battery']);
        $this->assertNotNull($with['battery']);
        $this->assertEquals($without['total_investment_bam'], $response->json('system.total_investment_bam'));
    }

    public function test_one_hourly_request_serves_both_scenarios(): void
    {
        $this->postJson(route('calculator.calculate'), self::INPUT)->assertOk();

        Http::assertSentCount(2); // PVcalc + seriescalc
    }

    public function test_a_saved_project_with_a_battery_uses_a_matching_hybrid_inverter(): void
    {
        $project = $this->savedProject(User::factory()->create(['role' => 'customer']), ['include_battery' => '1']);

        $this->assertTrue($project->include_battery);
        $this->assertSame('hibridni', $project->inverter->type);
        $this->assertSame($project->battery->voltage_class, $project->inverter->battery_voltage);
        $this->assertEquals($project->scenario_comparison['with_battery']['total_investment_bam'], $project->total_investment_bam);
    }

    public function test_a_chosen_battery_is_respected_and_without_one_no_battery_is_saved(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $hv = Battery::where('voltage_class', 'hv')->firstOrFail();

        $with = $this->savedProject($customer, ['include_battery' => '1', 'battery_id' => $hv->id]);
        $without = $this->savedProject($customer);

        $this->assertSame($hv->id, $with->battery_id);
        $this->assertSame('hv', $with->inverter->battery_voltage);
        $this->assertNull($without->battery_id);
        $this->assertNotSame('hibridni', $without->inverter->type);
    }

    public function test_ordering_a_battery_fails_clearly_when_no_inverter_supports_one(): void
    {
        Inverter::where('type', 'hibridni')->delete();

        $this->postJson(route('calculator.calculate'), self::INPUT + ['include_battery' => true])->assertStatus(422);
        $this->postJson(route('calculator.calculate'), self::INPUT)
            ->assertOk()->assertJsonPath('scenarios.with_battery', null);
    }

    public function test_the_designer_can_add_a_battery_only_with_a_compatible_inverter(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $designer = User::factory()->create(['role' => 'designer']);
        $project = $this->savedProject($customer);
        $this->actingAs($customer)->post(route('projects.submit', $project));
        $this->actingAs($designer)->post(route('review.claim', $project));

        $battery = Battery::where('voltage_class', 'lv')->firstOrFail();
        $hybrid = Inverter::where('battery_voltage', 'lv')->orderBy('rated_power_kw')->firstOrFail();
        $form = [
            'panel_id' => $project->panel_id, 'panel_quantity' => $project->panel_quantity,
            'inverter_id' => $project->inverter_id, 'inverter_quantity' => 1, 'battery_id' => $battery->id,
            'electricity_price_bam_kwh' => 0.18, 'self_consumption_percent' => '', 'installation_cost_bam' => 5000,
        ];

        $this->actingAs($designer)->put(route('review.updateDesign', $project), $form)->assertSessionHas('error');
        $this->assertNull($project->fresh()->battery_id);

        $this->actingAs($designer)->put(route('review.updateDesign', $project), ['inverter_id' => $hybrid->id] + $form)
            ->assertSessionHas('success');

        $project->refresh();
        $this->assertSame($battery->id, $project->battery_id);
        $this->assertTrue($project->include_battery);
        // Scenarij bez baterije: trošak ugradnje umanjen za radove na bateriji.
        $panels = $project->panel_quantity * $project->panel->price_bam;
        $without = Inverter::where('type', '!=', 'hibridni')->where('max_pv_power_kw', '>=', $project->system_power_kwp)
            ->orderBy('max_pv_power_kw')->orderBy('price_bam')->firstOrFail();
        $this->assertEqualsWithDelta(
            $panels + $without->price_bam + 5000 - 600,
            $project->scenario_comparison['without_battery']['total_investment_bam'],
            0.01,
        );
    }

    public function test_a_manual_value_stays_stable_when_the_designer_saves_twice(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $designer = User::factory()->create(['role' => 'designer']);
        $project = $this->savedProject($customer, ['include_battery' => '1', 'self_consumption_percent' => 40]);

        $this->assertSame('manual', $project->self_consumption_source);
        $this->assertEquals(40, $project->scenario_comparison['without_battery']['self_consumption_percent']);
        $this->assertGreaterThan(40, $project->self_consumption_percent);

        $this->actingAs($customer)->get(route('projects.edit', $project))->assertOk()->assertSee('value="40"', false);

        $this->actingAs($customer)->post(route('projects.submit', $project));
        $this->actingAs($designer)->post(route('review.claim', $project));
        $this->actingAs($designer)->get(route('review.show', $project))->assertOk()->assertSee('value="40"', false);
    }

    public function test_pages_show_the_comparison_and_warn_about_old_projects(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $project = $this->savedProject($customer);

        $this->actingAs($customer)->get(route('projects.show', $project))->assertOk()->assertSee('Sa baterijom');

        $project->update(['scenario_comparison' => null, 'self_consumption_source' => null]);
        $this->actingAs($customer)->get(route('projects.show', $project))->assertOk()->assertSee('starom, grubom procjenom');
    }

    public function test_only_the_admin_manages_batteries(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $designer = User::factory()->create(['role' => 'designer']);
        $data = Battery::factory()->make(['model' => 'NEW-1'])->toArray();

        $this->actingAs($designer)->get(route('admin.batteries.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.batteries.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.batteries.create'))->assertOk();
        $this->actingAs($admin)->post(route('admin.batteries.store'), $data)->assertSessionHasNoErrors();

        $battery = Battery::where('model', 'NEW-1')->firstOrFail();
        $this->actingAs($admin)->get(route('admin.batteries.edit', $battery))->assertOk();
        $this->actingAs($admin)->put(route('admin.batteries.update', $battery), ['price_bam' => 999] + $data)->assertSessionHasNoErrors();
        $this->assertEquals(999, $battery->fresh()->price_bam);
        $this->actingAs($admin)->delete(route('admin.batteries.destroy', $battery));
        $this->assertModelMissing($battery);
    }
}
