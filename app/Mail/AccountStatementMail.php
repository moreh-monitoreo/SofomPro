<?php

namespace App\Mail;

use App\Models\AccountStatement;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Envío del estado de cuenta mensual al cliente, con el PDF adjunto. */
class AccountStatementMail extends Mailable
{
    public function __construct(public AccountStatement $statement, public string $pdf)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Tu estado de cuenta de '.$this->statement->label());
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.account-statement', with: [
            'customer' => $this->statement->loan->customer,
            'label' => $this->statement->label(),
            'totals' => $this->statement->totals,
            'url' => url(route('dashboard', absolute: false)),
        ]);
    }

    public function attachments(): array
    {
        $period = $this->statement->period_start->format('Y-m');

        return [Attachment::fromData(fn () => $this->pdf, "estado-de-cuenta-{$period}.pdf")->withMime('application/pdf')];
    }
}
