<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};
use Illuminate\Queue\SerializesModels;

/**
 * Ao proprio Admin: o link de uso unico (30 min) que autoriza o computador onde ele pediu
 * (ADR-0035). O link abre uma pagina com o botao: abrir o link nao aprova nada sozinho.
 */
class ConfirmarComputadorMailable extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?string $nomeDoComputador,
        public string $navegador,
        public string $quando,
        public string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Autorizar um computador novo na sua conta? — Meu Negócio');
    }

    public function content(): Content
    {
        return new Content(markdown: 'seguranca::emails.confirmar-computador');
    }
}
