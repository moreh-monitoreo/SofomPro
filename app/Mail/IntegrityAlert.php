<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Aviso a los administradores: documentos de expedientes que faltan o cambiaron. */
class IntegrityAlert extends Mailable
{
    public function __construct(public Collection $problems, public Collection $chains)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Alerta: expedientes con documentos alterados o faltantes');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.integrity-alert', with: [
            'auditUrl' => url(route('admin.audit.index', absolute: false)),
        ]);
    }
}
