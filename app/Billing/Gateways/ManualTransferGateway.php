<?php

namespace App\Billing\Gateways;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Transfer bank manual: klien transfer ke rekening di config billing.manual,
 * lalu mengisi nomor referensi. Admin platform mencocokkan mutasi rekening
 * dan menekan Konfirmasi. Tidak memanggil layanan luar apa pun.
 */
class ManualTransferGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return 'Transfer bank (konfirmasi manual)';
    }

    public function instructions(Invoice $invoice): array
    {
        $bank = (array) config('billing.manual', []);
        $ready = filled($bank['bank_name'] ?? null) && filled($bank['account_number'] ?? null);

        if (! $ready) {
            return [
                'title' => 'Transfer bank',
                'lines' => ['Rekening tujuan belum diatur. Hubungi admin Paketpas untuk cara pembayaran.'],
                'ready' => false,
            ];
        }

        return [
            'title' => 'Transfer bank',
            'lines' => array_values(array_filter([
                'Bank: '.$bank['bank_name'],
                'No. rekening: '.$bank['account_number'],
                filled($bank['account_name'] ?? null) ? 'Atas nama: '.$bank['account_name'] : null,
                'Jumlah: '.Invoice::rupiah($invoice->total),
                'Berita transfer: '.$invoice->number,
                'Setelah transfer, isi nomor referensi di bawah. Invoice lunas setelah dikonfirmasi admin Paketpas.',
            ])),
            'ready' => true,
        ];
    }

    public function fields(): array
    {
        return ['reference', 'note'];
    }

    public function initiate(Invoice $invoice, array $input, ?User $user): PaymentAttempt
    {
        $payment = new Payment([
            'invoice_id' => $invoice->id,
            'gateway' => $this->key(),
            'amount' => $invoice->total,
            'reference' => $input['reference'] ?? null,
            'note' => $input['note'] ?? null,
            'submitted_by' => $user?->id,
        ]);
        $payment->status = Payment::PENDING;
        $payment->save();

        return new PaymentAttempt($payment);
    }

    public function handleWebhook(Request $request): ?Payment
    {
        throw new NotFoundHttpException;
    }

    public function requiresManualReview(): bool
    {
        return true;
    }
}
