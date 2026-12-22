<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope};
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Aos Admins da rede: alguem da equipe pediu para usar o sistema num computador novo (ADR-0035).
 * O botao so leva ao sistema — este e-mail nao aprova nada sozinho (um e-mail encaminhado ou
 * vazado nao libera ninguem).
 */
class PedidoDeComputadorMailable extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nomeDaPessoa,
        public ?string $nomeDoComputador,
        public string $navegador,
        public string $quando,
        public string $link,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: Str::squish($this->nomeDaPessoa).' pediu acesso por um computador novo — Meu Negócio');
    }

    public function content(): Content
    {
        return new Content(markdown: 'seguranca::emails.pedido-de-computador');
    }
}
