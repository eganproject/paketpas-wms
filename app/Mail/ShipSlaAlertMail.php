<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Pengingat batas kirim ke kepala gudang (App\Automation\ShipSlaNotifier). */
class ShipSlaAlertMail extends Mailable
{
    /** @param  array<string, list<array<string, mixed>>>  $groups  gudang => resi */
    public function __construct(
        public ?string $tenant,
        public int $hours,
        public array $groups,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        $count = array_sum(array_map('count', $this->groups));
        $overdue = collect($this->groups)->flatten(1)->where('overdue', true)->count();

        return new Envelope(subject: ($overdue > 0 ? "⚠ {$overdue} lewat batas · " : '')."{$count} pesanan harus segera dikirim · {$this->tenant}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.ship-sla-alert');
    }
}
