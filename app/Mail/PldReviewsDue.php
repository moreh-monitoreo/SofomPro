<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/** Resumen para el oficial de cumplimiento: expedientes por actualizar y avisos del comité pendientes. */
class PldReviewsDue extends Mailable
{
    /** @param list<array> $notices */
    public function __construct(public Collection $due, public array $notices, public ?Collection $reports = null, public ?array $quarter = null)
    {
        $this->reports ??= collect();
    }

    public function envelope(): Envelope
    {
        $parts = array_filter([
            $this->quarter ? "reporte trimestral {$this->quarter['period']} sin presentar" : null,
            $this->reports->count() ? $this->reports->count().' reporte(s) a la autoridad por vencer' : null,
            $this->due->count() ? $this->due->count().' expediente(s) por actualizar' : null,
            $this->notices ? count($this->notices).' aviso(s) del comité pendientes' : null,
        ]);

        return new Envelope(subject: 'PLD: '.implode(' y ', $parts));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.pld-reviews-due', with: [
            'url' => url(route('pld.index', absolute: false)),
            'committeeUrl' => url(route('pld.committee.index', absolute: false)),
        ]);
    }
}
