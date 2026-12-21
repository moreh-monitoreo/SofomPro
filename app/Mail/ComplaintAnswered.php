<?php

namespace App\Mail;

use App\Models\Complaint;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Respuesta (dictamen) de la UNE al cliente. */
class ComplaintAnswered extends Mailable
{
    public function __construct(public Complaint $complaint)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Respuesta a tu solicitud (folio {$this->complaint->folio})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.complaint-answered', with: [
            'une' => config('promas.une'),
            'type' => Complaint::TYPES[$this->complaint->type] ?? $this->complaint->type,
            'resolution' => Complaint::RESOLUTIONS[$this->complaint->resolution] ?? $this->complaint->resolution,
        ]);
    }
}
