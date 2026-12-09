<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Resumen de quejas de la UNE próximas a vencer o vencidas. */
class ComplaintsDue extends Mailable
{
    public function __construct(public Collection $complaints)
    {
    }

    public function envelope(): Envelope
    {
        $overdue = $this->complaints->filter(fn ($c) => $c->businessDaysLeft() < 0)->count();

        return new Envelope(subject: 'UNE: '.$this->complaints->count().' queja(s) por vencer'.($overdue ? " ({$overdue} vencidas)" : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.complaints-due', with: [
            'url' => url(route('complaints.index', absolute: false)),
        ]);
    }
}
