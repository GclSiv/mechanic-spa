<?php

namespace Database\Factories;

use App\Models\RepairOrder;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Seguimiento válido por defecto. Cubre las columnas NOT NULL reales de follow_ups:
 * repair_order_id (sin FK física), description (text) y date (datetime).
 * mechanic_id es nullable desde 2026_04_22; evidence_photos es nullable, así que no se generan aquí.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\FollowUp>
 */
class FollowUpFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'repair_order_id' => RepairOrder::factory(),
            'description'     => 'Seguimiento de prueba ' . $this->faker->sentence(3),
            'date'            => now(),
        ];
    }
}
