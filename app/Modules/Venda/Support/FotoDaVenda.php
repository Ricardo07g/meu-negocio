<?php

declare(strict_types=1);

namespace App\Modules\Venda\Support;

use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\DTOs\{RecebimentoData, VenderEtapasData};
use App\Support\Venda\CalculoDoDesconto;
use Carbon\Carbon;

/**
 * A foto da venda que pede (ou usa) uma aprovacao de desconto (spec 2026-12-22, secao 10; ADR-0040).
 * Montada SEMPRE no servidor, do formulario + cadastro, pelos mesmos construtores ao pedir e ao
 * gravar: a venda so sai se a impressao digital das duas for igual.
 *
 * Entra tudo o que muda valor, quem, o que, quando e como paga. Fica de fora o que nao muda o
 * negocio: observacao, competencia e nomes. Os nomes vao nos dados (o detalhe do pedido mostra),
 * com o prefixo `nome_`, que a impressao digital ignora — renomear um produto nao derruba nada.
 *
 * Dinheiro em centavos inteiros; linhas, sessoes e recebimentos em ordem fixa.
 */
final class FotoDaVenda
{
    private const PREFIXO_FORA_DA_IMPRESSAO = 'nome_';

    /** @param  array<string, mixed>  $dados */
    private function __construct(private readonly array $dados) {}

    public static function deProdutos(int $empresaId, ?int $clienteId, CalculoDoDesconto $calculo, PagamentoDaVenda $pagamento, ?string $data = null): self
    {
        $linhas = array_map(fn (array $l): array => [
            'produto_id' => (int) $l['produto_id'],
            'nome_item' => (string) $l['descricao'],
            'quantidade' => (int) $l['quantidade'],
            'tabela' => (int) $l['tabela'],
            'cobrado' => (int) $l['cobrado'],
        ], $calculo->linhasEmCentavos());

        usort($linhas, fn (array $a, array $b): int => [$a['produto_id'], $a['quantidade'], $a['cobrado']] <=> [$b['produto_id'], $b['quantidade'], $b['cobrado']]);

        return self::montar('produto', $empresaId, $clienteId, $linhas, null, $pagamento, $data === null ? null : Carbon::parse($data)->toDateString());
    }

    public static function deServicoUnico(int $empresaId, AgendamentoData $agendamento, CalculoDoDesconto $calculo, PagamentoDaVenda $pagamento): self
    {
        return self::deServico('unico', $empresaId, $agendamento->cliente_id, (int) $agendamento->servico_id, (int) $agendamento->atendente_id, [
            $agendamento->inicio?->format('Y-m-d H:i') ?? '',
        ], $calculo, $pagamento);
    }

    public static function deEtapas(int $empresaId, VenderEtapasData $venda, CalculoDoDesconto $calculo, PagamentoDaVenda $pagamento): self
    {
        $sessoes = [];

        foreach (array_values($venda->datas) as $i => $data) {
            // A mesma regra da VenderEtapasAction: sem horario proprio, vale o horario da venda.
            $sessoes[] = Carbon::parse($data.' '.($venda->horarios[$i] ?? $venda->horario))->format('Y-m-d H:i');
        }

        sort($sessoes);

        return self::deServico('etapas', $empresaId, $venda->cliente_id, $venda->servico_id, $venda->atendente_id, $sessoes, $calculo, $pagamento);
    }

    /** @return array<string, mixed> */
    public function dados(): array
    {
        return $this->dados;
    }

    /** SHA-256 da foto, sem os nomes. */
    public function impressao(): string
    {
        return hash('sha256', self::canonico($this->dados));
    }

    /**
     * A unica diferenca para a foto guardada e o preco do cadastro? Serve para a recusa dizer o
     * que houve ("os precos mudaram"), nao para aceitar a venda.
     *
     * @param  array<string, mixed>  $guardada
     */
    public function soMudouATabela(array $guardada): bool
    {
        return self::canonico($this->dados) !== self::canonico($guardada)
            && self::canonico(self::semTabela($this->dados)) === self::canonico(self::semTabela($guardada));
    }

    /** @param  list<string>  $sessoes */
    private static function deServico(string $tipo, int $empresaId, ?int $clienteId, int $servicoId, int $atendenteId, array $sessoes, CalculoDoDesconto $calculo, PagamentoDaVenda $pagamento): self
    {
        $nome = (string) (Servico::find($servicoId)->nome ?? '');

        $linhas = array_map(fn (array $l): array => [
            'nome_item' => $nome,
            'quantidade' => count($sessoes),
            'tabela' => (int) $l['tabela'],
            'cobrado' => (int) $l['cobrado'],
        ], $calculo->linhasEmCentavos());

        return self::montar($tipo, $empresaId, $clienteId, $linhas, [
            'servico_id' => $servicoId,
            'atendente_id' => $atendenteId,
            'nome_atendente' => (string) (Usuario::find($atendenteId)->nome ?? ''),
            'sessoes' => $sessoes,
        ], $pagamento);
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @param  array<string, mixed>|null  $servico
     */
    private static function montar(string $tipo, int $empresaId, ?int $clienteId, array $linhas, ?array $servico, PagamentoDaVenda $pagamento, ?string $data = null): self
    {
        return new self([
            'tipo' => $tipo,
            'empresa_id' => $empresaId,
            'cliente_id' => $clienteId,
            'nome_cliente' => $clienteId === null ? null : Cliente::find($clienteId)?->nome,
            'data' => $data,
            'linhas' => $linhas,
            'servico' => $servico,
            'pagamento' => self::pagamento($pagamento),
        ]);
    }

    /** @return array<string, mixed> */
    private static function pagamento(PagamentoDaVenda $pagamento): array
    {
        $recebimentos = array_map(fn (RecebimentoData $r): array => [
            'forma_pagamento_id' => (int) $r->forma->id,
            'nome_forma' => (string) $r->forma->nome,
            'valor' => self::centavos($r->valor),
            'parcelas_cartao' => $r->parcelas_cartao,
        ], array_values($pagamento->recebimentos));

        usort($recebimentos, fn (array $a, array $b): int => [$a['forma_pagamento_id'], $a['valor'], $a['parcelas_cartao']] <=> [$b['forma_pagamento_id'], $b['valor'], $b['parcelas_cartao']]);

        return [
            'condicao' => $pagamento->condicao->value,
            'recebimentos' => $recebimentos,
            // So o carne tem datas a combinar: a vista vence no proprio dia, e a aprovacao pode
            // sair depois da meia-noite.
            'carne' => ! $pagamento->condicao->geraParcelas() ? null : [
                'canal' => $pagamento->formaRecebimentoPrazo?->value,
                'numero_parcelas' => $pagamento->numeroParcelas,
                'primeiro_vencimento' => $pagamento->primeiroVencimento?->toDateString(),
                'parcelas' => array_map(fn (array $p): array => [
                    'numero' => (int) $p['numero'],
                    'valor' => self::centavos((float) $p['valor']),
                    'vencimento' => Carbon::parse($p['data_vencimento'])->toDateString(),
                ], array_values($pagamento->parcelasPersonalizadas ?? [])),
            ],
        ];
    }

    /** @param  array<mixed>  $dados */
    private static function canonico(array $dados): string
    {
        return (string) json_encode(self::semNomes($dados), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<mixed>  $dados
     * @return array<mixed>
     */
    private static function semNomes(array $dados): array
    {
        $limpo = [];

        foreach ($dados as $chave => $valor) {
            if (is_string($chave) && str_starts_with($chave, self::PREFIXO_FORA_DA_IMPRESSAO)) {
                continue;
            }

            $limpo[$chave] = is_array($valor) ? self::semNomes($valor) : $valor;
        }

        return $limpo;
    }

    /**
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private static function semTabela(array $dados): array
    {
        $dados['linhas'] = array_map(function (array $linha): array {
            unset($linha['tabela']);

            return $linha;
        }, (array) ($dados['linhas'] ?? []));

        return $dados;
    }

    private static function centavos(float $reais): int
    {
        return (int) round($reais * 100);
    }
}
