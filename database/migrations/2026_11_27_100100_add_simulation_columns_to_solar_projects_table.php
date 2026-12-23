<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('solar_projects', function (Blueprint $table) {
            // Samopotrošnja se više ne pretpostavlja (ranije default 65 %).
            $table->decimal('self_consumption_percent', 5, 2)->nullable()->default(null)->change();
        });

        Schema::table('solar_projects', function (Blueprint $table) {
            // 'simulated' ili 'manual'; null = stari projekat sa grubom procjenom.
            $table->string('self_consumption_source')->nullable();
            $table->decimal('self_sufficiency_percent', 5, 2)->nullable();
            $table->boolean('include_battery')->default(false);
            $table->foreignId('battery_id')->nullable()->constrained('batteries')->onDelete('set null');
            $table->decimal('battery_cost_bam', 10, 2)->nullable();
            // Uporedni rezultati bez baterije i sa baterijom (snapshot).
            $table->json('scenario_comparison')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('solar_projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('battery_id');
            $table->dropColumn([
                'self_consumption_source', 'self_sufficiency_percent', 'include_battery',
                'battery_cost_bam', 'scenario_comparison',
            ]);
        });
    }
};
