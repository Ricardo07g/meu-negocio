<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes;

/**
 * Uma escolha de um `ItemComAjustes`: um grupo na tela (radios em `opcoes`, caixinhas em `caixas`).
 * `opcoes` traz, por valor, o rotulo, a explicacao sob ele e os textos da janela do codigo.
 */
final readonly class AjusteDoItem
{
    public const OPCOES = 'opcoes';

    public const CAIXAS = 'caixas';

    /**
     * @param  array<int|string, array<string, string>>  $opcoes  rotulo, explicacao, pergunta e efeito (caixas: tambem perguntaAoDesmarcar e efeitoAoDesmarcar)
     * @param  string|list<string>  $valor  o gravado: texto num grupo de opcoes, lista num de caixas
     * @param  list<string>  $desabilitadas  opcoes que nao valem com as outras escolhas de agora
     */
    public function __construct(
        public string $chave,
        public string $legenda,
        public string $tipo,
        public array $opcoes,
        public string|array $valor,
        public ?string $ajuda = null,
        public array $desabilitadas = [],
        public ?string $motivoDasDesabilitadas = null,
        public bool $emLinha = false,
    ) {}

    /** Marcada agora? (radio: o valor gravado; caixa: esta na lista gravada) */
    public function marcada(string $opcao): bool
    {
        return is_array($this->valor) ? in_array($opcao, $this->valor, true) : $this->valor === $opcao;
    }
}
