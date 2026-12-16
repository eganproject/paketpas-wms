<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Laporan harian otomatis ke pemilik (App\Automation\DailyReportSender). */
class DailyReportMail extends Mailable
{
    /** @param  array<string, mixed>  $report */
    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Laporan harian {$this->report['tenant']} · {$this->report['day_label']}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.daily-report');
    }
}
