<?php

namespace App\Http\Requests\Admin;

use App\Models\StockAdjustment;
use Illuminate\Validation\Rule;

class UpdateStockAdjustmentRequest extends StoreStockAdjustmentRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('adjustments.update');
    }

    /**
     * Dokumen lama boleh menyimpan ulang alasannya walau alasan itu sudah
     * tidak ditawarkan untuk dokumen baru.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $adjustment = $this->route('adjustment');

        return [
            ...parent::rules(),
            'reason' => ['required', Rule::in(StockAdjustment::reasonsFor(
                $adjustment instanceof StockAdjustment ? $adjustment : null
            ))],
        ];
    }
}
