<?php

namespace Database\Factories\Laboratory;

use App\Models\Laboratory\LaboratoryInvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LaboratoryInvoiceItem> */
final class LaboratoryInvoiceItemFactory extends Factory
{
    protected $model = LaboratoryInvoiceItem::class;

    /**
     * Pass clinic_id, a draft laboratory_invoice_id and a case_id already sent to that bill's laboratory.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['quantity' => '1', 'unit_cost' => '1000', 'line_total' => '1000'];
    }
}
