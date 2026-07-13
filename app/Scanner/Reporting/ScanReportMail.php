<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ScanReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public ReportData $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.scan-report', with: ['data' => $this->data]);
    }

    private function subjectLine(): string
    {
        $store = $this->data->store->name;

        return match (true) {
            $this->data->status === 'failed' => "Scan could not complete — {$store}",
            $this->data->isClean => "All clear ✓ — {$store}",
            $this->data->worstSeverity !== null => "{$this->data->worstSeverity} findings — {$store}",
            default => "Scan completed with errors — {$store}",
        };
    }
}
