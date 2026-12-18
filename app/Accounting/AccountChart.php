<?php

namespace App\Accounting;

use App\Models\Account;
use App\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * Bagan akun bawaan dan pencarian akun lewat system_key.
 *
 * system_key adalah kontrak dengan modul lain (Pembelian, Produksi,
 * Penggajian): kodenya tetap, sedangkan kode dan nama akun bebas diubah
 * klien. Akun bawaan dibuat otomatis saat pertama dipakai, dan akun bawaan
 * yang ditambahkan di versi berikutnya ikut dibuat tanpa menyentuh akun klien.
 */
class AccountChart
{
    /** @var array<string, array{0: string, 1: string, 2: string}> system_key => [kode, nama, tipe] */
    public const DEFAULTS = [
        'cash' => ['1-1100', 'Kas & Bank', 'asset'],
        'receivable' => ['1-1200', 'Piutang Usaha', 'asset'],
        'marketplace_receivable' => ['1-1300', 'Piutang Marketplace', 'asset'],
        'employee_receivable' => ['1-1250', 'Piutang Karyawan (Kasbon)', 'asset'],
        'inventory_goods' => ['1-1400', 'Persediaan Barang Jadi', 'asset'],
        'inventory_materials' => ['1-1410', 'Persediaan Bahan Baku', 'asset'],
        'inventory_wip' => ['1-1420', 'Barang Dalam Proses (WIP)', 'asset'],
        'input_vat' => ['1-1500', 'PPN Masukan', 'asset'],
        'fixed_assets' => ['1-2100', 'Aset Tetap', 'asset'],
        'accounts_payable' => ['2-1100', 'Utang Usaha', 'liability'],
        'grni' => ['2-1200', 'Barang Diterima Belum Ditagih', 'liability'],
        'salaries_payable' => ['2-1300', 'Utang Gaji', 'liability'],
        'bpjs_payable' => ['2-1400', 'Utang BPJS', 'liability'],
        'pph21_payable' => ['2-1500', 'Utang PPh 21', 'liability'],
        'payroll_deductions_payable' => ['2-1600', 'Utang Potongan Gaji Lain', 'liability'],
        'production_cost_payable' => ['2-1700', 'Utang Biaya Produksi', 'liability'],
        'other_payable' => ['2-1800', 'Utang Usaha Lain-lain', 'liability'],
        'owner_equity' => ['3-1000', 'Modal Pemilik', 'equity'],
        'retained_earnings' => ['3-2000', 'Laba Ditahan', 'equity'],
        'opening_balance' => ['3-9000', 'Ekuitas Saldo Awal', 'equity'],
        'opening_inventory_equity' => ['3-9100', 'Ekuitas Saldo Awal Persediaan', 'equity'],
        'sales' => ['4-1000', 'Penjualan', 'revenue'],
        // Kontra pendapatan: saldonya debit, mengurangi total pendapatan.
        'sales_returns' => ['4-1100', 'Retur Penjualan', 'revenue'],
        'other_income' => ['4-9000', 'Pendapatan Lain-lain', 'revenue'],
        'purchase_discount' => ['4-9100', 'Potongan Pembelian', 'revenue'],
        'claim_income' => ['4-9200', 'Pendapatan Klaim & Ganti Rugi', 'revenue'],
        'cogs' => ['5-1000', 'Harga Pokok Penjualan', 'expense'],
        'inventory_adjustment' => ['5-2000', 'Selisih & Penyesuaian Persediaan', 'expense'],
        'production_loss' => ['5-3000', 'Kerugian Produksi', 'expense'],
        'freight_in' => ['5-4000', 'Ongkos Angkut Pembelian', 'expense'],
        'salary_expense' => ['6-1100', 'Beban Gaji & Tunjangan', 'expense'],
        'bpjs_expense' => ['6-1200', 'Beban BPJS Perusahaan', 'expense'],
        'reimbursement_expense' => ['6-1300', 'Beban Reimbursement Karyawan', 'expense'],
        'marketplace_fees' => ['6-2000', 'Beban Marketplace (komisi, layanan)', 'expense'],
        'shipping_expense' => ['6-2100', 'Beban Pengiriman', 'expense'],
        'rent_expense' => ['6-3000', 'Beban Sewa', 'expense'],
        'utilities_expense' => ['6-3100', 'Beban Listrik, Air & Internet', 'expense'],
        'other_expense' => ['6-9000', 'Beban Lain-lain', 'expense'],
    ];

    /** @var array<int, array<string, int>> tenant => system_key => account id */
    protected array $memo = [];

    /** Buat akun bawaan yang belum ada untuk tenant aktif. */
    public function ensure(): void
    {
        $tenant = TenantContext::current()->require();
        $existing = Account::query()->pluck('id', 'system_key')->filter(fn ($id, $key) => $key !== '')->all();
        $codes = Account::query()->pluck('code')->all();

        foreach (self::DEFAULTS as $key => [$code, $name, $type]) {
            if (isset($existing[$key])) {
                continue;
            }

            // Kode bawaan sudah dipakai akun buatan klien: beri akhiran.
            $finalCode = $code;
            for ($i = 1; in_array($finalCode, $codes, true); $i++) {
                $finalCode = "{$code}-{$i}";
            }

            $account = Account::create(['code' => $finalCode, 'name' => $name, 'type' => $type, 'system_key' => $key]);
            $codes[] = $finalCode;
            $existing[$key] = $account->id;
        }

        $this->memo[$tenant] = $existing;
    }

    /** Id akun untuk system_key, membuat bagan bawaan bila perlu. */
    public function id(string $systemKey): int
    {
        $tenant = TenantContext::current()->require();

        if (! isset($this->memo[$tenant][$systemKey])) {
            $this->ensure();
        }

        if (! isset($this->memo[$tenant][$systemKey])) {
            throw ValidationException::withMessages(['account' => "Akun sistem {$systemKey} tidak dikenal."]);
        }

        return $this->memo[$tenant][$systemKey];
    }

    public function forget(): void
    {
        $this->memo = [];
    }
}
