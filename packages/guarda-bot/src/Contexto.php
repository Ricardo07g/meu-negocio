<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Http\Request;

/**
 * Onde um evento aconteceu, sem dado pessoal: ids, hash da sessao e rota.
 * O id cru da sessao nunca sai daqui (so o sha256 truncado).
 */
final readonly class Contexto
{
    public function __construct(
        public int|string|null $usuarioId,
        public ?string $sessao,
        public string $rota,
    ) {}

    public static function de(Request $request): self
    {
        $sessao = $request->hasSession()
            ? substr(hash('sha256', $request->session()->getId()), 0, 32)
            : null;

        return new self(
            usuarioId: $request->user()?->getAuthIdentifier(),
            sessao: $sessao,
            rota: $request->route()?->getName() ?? $request->path(),
        );
    }
}
