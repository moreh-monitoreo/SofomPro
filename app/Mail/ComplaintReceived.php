<?php

namespace App\Mail;

use App\Models\Complaint;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Acuse de recibo al cliente: folio de la queja o aclaración y fecha límite de respuesta de la UNE. */
class ComplaintReceived extends Mailable
{
    public function __construct(public Complaint $complaint)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Recibimos tu solicitud (folio {$this->complaint->folio})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.complaint-received', with: [
            'une' => config('promas.une'),
            'type' => Complaint::TYPES[$this->complaint->type] ?? $this->complaint->type,
        ]);
    }
}
