<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Refacción válida por defecto. Cubre los campos NOT NULL reales de la tabla parts:
 * name, sku (único), cost_price y sale_price. stock y low_stock_threshold tienen default en la BD.
 * category_id y barcode son nullable, así que no se generan aquí.
 *
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Part>
 */
class PartFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $costo = $this->faker->randomFloat(2, 20, 500);

        return [
            'name'                => 'Refacción ' . $this->faker->unique()->word(),
            'sku'                 => $this->faker->unique()->bothify('PRT-####-??'),
            'cost_price'          => $costo,
            'sale_price'          => round($costo * 1.5, 2),
            'stock'               => 0,
            'low_stock_threshold' => 2,
        ];
    }
}
