<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Mail;

use App\Modules\Seguranca\Enums\TipoAviso;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};
use Illuminate\Queue\SerializesModels;

/** Aviso generico: o que aconteceu, quando e um link para o sistema. Sem rastreio. */
class AvisoDeSegurancaMailable extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array{usuario?: string, quando: string, link: string, retido_ate?: string} $detalhes */
    public function __construct(
        public TipoAviso $tipo,
        public array $detalhes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->tipo->assunto());
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'seguranca::emails.aviso',
            with: [
                'texto' => $this->tipo->texto(),
                'detalhes' => $this->detalhes,
            ],
        );
    }
}
