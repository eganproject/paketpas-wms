<?php

namespace App\Http\Controllers\Admin\Accounting;

use App\Accounting\AccountChart;
use App\Accounting\AutoJournal;
use App\Accounting\JournalPoster;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Support\DateRange;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class JournalController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:journals.view', only: ['index', 'show']),
            new Middleware('can:journals.create', only: ['create', 'store', 'void', 'rebuild']),
        ];
    }

    public function index(Request $request): View
    {
        $journals = JournalEntry::query()
            ->search($request->string('search')->trim()->value())
            ->when($request->input('kind') === 'manual', fn ($query) => $query->where('is_manual', true))
            ->when($request->input('kind') === 'auto', fn ($query) => $query->where('is_manual', false))
            ->tap(fn ($query) => DateRange::constrain($query, 'date', $request->input('from'), $request->input('to')))
            ->when($this->sourceClass($request->input('source')), fn ($query, string $class) => $query->where('source_type', $class))
            ->when($request->integer('account'), fn ($query, int $account) => $query->whereHas('lines', fn ($lines) => $lines->where('account_id', $account)))
            ->with(['lines.account:id,code,name'])
            ->latest('date')->latest('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.journals.index', [
            'journals' => $journals,
            // Pilihan saringan Sumber dan Akun.
            'sources' => collect(JournalEntry::SOURCES)
                ->map(fn (array $source, string $class) => ['value' => Str::kebab(class_basename($class)), 'label' => $source['label']])
                ->values(),
            'accounts' => Account::query()->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /** Kode sumber di alamat (mis. purchase-bill) → nama kelas sumber jurnal. */
    protected function sourceClass(?string $source): ?string
    {
        if (! $source) {
            return null;
        }

        return collect(array_keys(JournalEntry::SOURCES))
            ->first(fn (string $class) => Str::kebab(class_basename($class)) === $source);
    }

    public function create(AccountChart $chart): View
    {
        $chart->ensure();

        return view('admin.journals.create', [
            'code' => JournalEntry::nextCode(),
            'accounts' => Account::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'type']),
        ]);
    }

    public function store(Request $request, JournalPoster $poster): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('tenant_id', TenantContext::current()->require())],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ], ['lines.min' => 'Jurnal butuh minimal dua baris.'], ['date' => 'tanggal', 'description' => 'keterangan']);

        $lines = collect($data['lines'])->map(fn ($line) => [
            'account' => (int) $line['account_id'],
            'debit' => (float) ($line['debit'] ?? 0),
            'credit' => (float) ($line['credit'] ?? 0),
            'memo' => $line['memo'] ?? null,
        ])->all();

        foreach ($lines as $index => $line) {
            if ($line['debit'] > 0 && $line['credit'] > 0) {
                throw ValidationException::withMessages(["lines.{$index}.debit" => 'Isi debit atau kredit saja, tidak keduanya.']);
            }
        }

        $debit = round(array_sum(array_column($lines, 'debit')), 2);
        $credit = round(array_sum(array_column($lines, 'credit')), 2);
        if ($debit <= 0 || abs($debit - $credit) > 0.004) {
            throw ValidationException::withMessages(['lines' => 'Total debit dan kredit harus sama dan lebih dari nol.']);
        }

        $normalized = $poster->normalize($lines);

        $entry = DB::transaction(function () use ($data, $normalized, $debit) {
            $entry = JournalEntry::create([
                'code' => JournalEntry::nextCode(),
                'date' => $data['date'],
                'description' => $data['description'],
                'purpose' => 'manual',
                'is_manual' => true,
                'total' => $debit,
                'user_id' => auth()->id(),
            ]);

            foreach ($normalized as $line) {
                $entry->lines()->create($line + ['date' => $data['date']]);
            }

            return $entry;
        });

        return redirect()->route('admin.journals.show', $entry)->with('success', "Jurnal {$entry->code} tersimpan.");
    }

    public function show(JournalEntry $journal): View
    {
        $journal->load(['lines.account:id,code,name,type', 'user:id,name']);

        return view('admin.journals.show', ['journal' => $journal]);
    }

    public function void(JournalEntry $journal): RedirectResponse
    {
        if (! $journal->is_manual) {
            return back()->with('error', 'Jurnal otomatis mengikuti dokumennya. Batalkan atau ubah dokumen asalnya.');
        }

        $journal->forceFill(['voided_at' => now()])->save();

        return back()->with('success', "Jurnal {$journal->code} dibatalkan.");
    }

    /** Jurnal ulang semua dokumen (mis. sesudah modul baru dinyalakan). */
    public function rebuild(AutoJournal $auto): RedirectResponse
    {
        $count = $auto->rebuild();

        return back()->with('success', "Jurnal otomatis dari {$count} dokumen sudah dibuat ulang.");
    }
}
