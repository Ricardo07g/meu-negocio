<?php

declare(strict_types=1);

namespace App\Support;

use SessionHandlerInterface;

/** O armazem de verdade da sessao, so para ler: gravar, apagar e limpar nao fazem nada (ver SessaoSomenteLeitura). */
final readonly class SessaoQueNaoGrava implements SessionHandlerInterface
{
    public function __construct(private SessionHandlerInterface $armazem) {}

    public function open(string $path, string $name): bool
    {
        return $this->armazem->open($path, $name);
    }

    public function close(): bool
    {
        return $this->armazem->close();
    }

    public function read(string $id): string|false
    {
        return $this->armazem->read($id);
    }

    public function write(string $id, string $data): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        return true;
    }

    public function gc(int $max_lifetime): int
    {
        return 0;
    }
}
