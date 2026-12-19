<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\DTOs;

use App\Modules\Auditoria\Enums\{CategoriaAuditoria, ModuloAuditoria, TipoAtor, TipoPontoDeAtencao};
use Carbon\CarbonImmutable;

/**
 * Uma atividade da trilha narrada pelo Narrador: a frase pronta e o que a tela, o PDF e a
 * planilha precisam para mostra-la. Uma operacao (lote) vira uma linha principal com as
 * demais em `subItens`.
 */
final readonly class LinhaAuditoria
{
    /**
     * @param  CarbonImmutable  $momento  no fuso da auditoria
     * @param  TipoAtor  $tipoAtor  pessoa, sistema, suporte ou nao identificado
     * @param  ?int  $pessoaId  quem agiu logado (null: sistema, suporte ou tentativa sem login)
     * @param  ?string  $entidade  rotulo do registro afetado ("Venda", "Cliente")
     * @param  ?string  $unidade  nome da empresa da atividade (null: atividade da rede)
     * @param  list<TipoPontoDeAtencao>  $tiposDeAtencao  so desta linha, na ordem do enum
     * @param  list<Mudanca>  $mudancas
     * @param  ?string  $operacao  o lote (`batch_uuid`), quando a atividade fez parte de um
     * @param  list<LinhaAuditoria>  $subItens  as outras linhas da operacao, na ordem em que foram gravadas
     */
    public function __construct(
        public int $id,
        public CarbonImmutable $momento,
        public string $hora,
        public ?int $pessoaId,
        public string $pessoa,
        public TipoAtor $tipoAtor,
        public string $frase,
        public ?ModuloAuditoria $modulo,
        public ?string $entidade,
        public ?string $unidade,
        public ?CategoriaAuditoria $categoria,
        public array $tiposDeAtencao,
        public array $mudancas,
        public ?string $ip,
        public ?string $navegador,
        public ?string $requestId,
        public ?string $operacao,
        public array $subItens = [],
    ) {}

    public function comFrase(string $frase): self
    {
        return new self(
            $this->id, $this->momento, $this->hora, $this->pessoaId, $this->pessoa, $this->tipoAtor, $frase,
            $this->modulo, $this->entidade, $this->unidade, $this->categoria, $this->tiposDeAtencao,
            $this->mudancas, $this->ip, $this->navegador, $this->requestId, $this->operacao, $this->subItens,
        );
    }

    /** @param list<LinhaAuditoria> $subItens */
    public function comSubItens(array $subItens): self
    {
        return new self(
            $this->id, $this->momento, $this->hora, $this->pessoaId, $this->pessoa, $this->tipoAtor, $this->frase,
            $this->modulo, $this->entidade, $this->unidade, $this->categoria, $this->tiposDeAtencao,
            $this->mudancas, $this->ip, $this->navegador, $this->requestId, $this->operacao, $subItens,
        );
    }

    /**
     * Tipos de atencao da operacao inteira (esta linha e os sub-itens), na ordem do enum.
     *
     * @return list<TipoPontoDeAtencao>
     */
    public function tiposDaOperacao(): array
    {
        $tipos = $this->tiposDeAtencao;
        foreach ($this->subItens as $item) {
            $tipos = [...$tipos, ...$item->tiposDeAtencao];
        }

        return array_values(array_filter(
            TipoPontoDeAtencao::cases(),
            fn (TipoPontoDeAtencao $tipo): bool => in_array($tipo, $tipos, true),
        ));
    }

    /** A operacao (esta linha ou algum sub-item) merece o olhar do dono. */
    public function pontoDeAtencao(): bool
    {
        return $this->tiposDaOperacao() !== [];
    }
}
