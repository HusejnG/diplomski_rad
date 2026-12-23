<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('batteries', function (Blueprint $table) {
            $table->id();
            $table->string('manufacturer');
            $table->string('model');
            $table->string('voltage_class'); // 'lv' (48 V) ili 'hv' - mora odgovarati hibridnom invertoru
            $table->decimal('capacity_kwh', 6, 2);
            $table->decimal('usable_capacity_kwh', 6, 2);
            $table->decimal('max_charge_kw', 6, 2);
            $table->decimal('max_discharge_kw', 6, 2);
            $table->unsignedInteger('cycle_life');
            $table->decimal('round_trip_efficiency_percent', 5, 2);
            $table->decimal('price_bam', 10, 2);
            $table->unsignedInteger('warranty_years');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('inverters', function (Blueprint $table) {
            // Samo za hibridne invertore: koju klasu baterije podržavaju.
            $table->string('battery_voltage')->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('inverters', fn (Blueprint $table) => $table->dropColumn('battery_voltage'));
        Schema::dropIfExists('batteries');
    }
};
