<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PayrollTaxBracket;
use App\Payroll\TaxDefaults;
use App\Payroll\TaxTables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Tabel Pajak: tarif TER bulanan kategori A/B/C dan tarif Pasal 17.
 *
 * Bawaannya sesuai PP 58/2023 dan UU HPP. Bila aturan berubah, klien bisa
 * memperbarui tabelnya sendiri tanpa menunggu pembaruan aplikasi.
 */
class PayrollTaxTableController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:payroll.view', only: ['index']),
            new Middleware('can:payroll.settings', except: ['index']),
        ];
    }

    public function index(): View
    {
        $tables = TaxTables::forCurrentTenant();
        $custom = PayrollTaxBracket::query()->distinct()->pluck('table_code')->all();

        return view('admin.payroll-tax.index', [
            'tables' => collect(TaxDefaults::TABLES)->map(fn (string $label, string $code) => [
                'code' => $code,
                'label' => $label,
                'is_custom' => in_array($code, $custom, true),
                'rows' => collect($tables[$code])->map(fn (array $row) => ['upper_limit' => $row[0], 'rate' => $row[1]])->values(),
            ])->values(),
            'ptkp' => TaxDefaults::PTKP_CATEGORY,
            'source' => 'PP 58/2023 jo. PMK 168/2023 (TER) dan Pasal 17 UU PPh jo. UU HPP 7/2021.',
        ]);
    }

    public function update(Request $request, string $table): RedirectResponse
    {
        abort_unless(array_key_exists($table, TaxDefaults::TABLES), 404);

        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.upper_limit' => ['nullable', 'numeric', 'min:0'],
            'rows.*.rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ], [
            'rows.*.rate.required' => 'Isi tarif.',
        ]);

        $rows = array_values($data['rows']);
        $last = count($rows) - 1;
        $previous = -1.0;

        foreach ($rows as $index => $row) {
            $upper = $row['upper_limit'];

            if ($index === $last) {
                if ($upper !== null && $upper !== '') {
                    throw ValidationException::withMessages(["rows.{$index}.upper_limit" => 'Baris terakhir harus tanpa batas atas (kosongkan).']);
                }

                continue;
            }

            if ($upper === null || $upper === '') {
                throw ValidationException::withMessages(["rows.{$index}.upper_limit" => 'Isi batas atas. Hanya baris terakhir yang boleh kosong.']);
            }

            if ((float) $upper <= $previous) {
                throw ValidationException::withMessages(["rows.{$index}.upper_limit" => 'Batas atas harus lebih besar dari baris sebelumnya.']);
            }

            $previous = (float) $upper;
        }

        DB::transaction(function () use ($table, $rows) {
            PayrollTaxBracket::query()->where('table_code', $table)->delete();

            foreach ($rows as $row) {
                PayrollTaxBracket::create([
                    'table_code' => $table,
                    'upper_limit' => $row['upper_limit'] === '' ? null : $row['upper_limit'],
                    'rate' => $row['rate'],
                ]);
            }
        });

        return back()->with('success', TaxDefaults::TABLES[$table].' disimpan.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate(['table' => ['required', Rule::in(array_keys(TaxDefaults::TABLES))]]);

        PayrollTaxBracket::query()->where('table_code', $data['table'])->delete();

        return back()->with('success', TaxDefaults::TABLES[$data['table']].' dikembalikan ke bawaan.');
    }
}
