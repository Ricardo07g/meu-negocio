<?php

declare(strict_types=1);

namespace App\Modules\Venda\Support;

use App\Modules\Agenda\DTOs\AgendamentoData;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Servico\Models\Servico;
use App\Modules\Venda\DTOs\VenderEtapasData;
use App\Support\Venda\CalculoDoDesconto;
use Carbon\Carbon;
use LogicException;

/**
 * O formulario de venda ja lido (LeitorDaVenda): um tipo so e os dados dele. Gravar a venda e pedir
 * a aprovacao do desconto partem DAQUI, para as duas verem a mesma venda.
 */
final readonly class VendaLida
{
    public const PRODUTO = 'produto';

    public const UNICO = 'unico';

    public const ETAPAS = 'etapas';

    /** Cobranca de um atendimento que ja existe na agenda: valor do cadastro, sem desconto. */
    public const COBRANCA = 'cobranca';

    /** @param  array<int, array<string, mixed>>  $itens */
    public function __construct(
        public string $tipo,
        public int $empresaId,
        public PagamentoDaVenda $pagamento,
        public Carbon $mesReferencia,
        public ?int $clienteId = null,
        public array $itens = [],
        public ?string $data = null,
        public ?string $observacao = null,
        public ?Servico $servico = null,
        public ?AgendamentoData $agendamento = null,
        public ?VenderEtapasData $etapas = null,
        public ?float $valorCobrado = null,
        public ?Agendamento $emCobranca = null,
    ) {}

    public function calculo(): CalculoDoDesconto
    {
        return match ($this->tipo) {
            self::PRODUTO => CalculoDoDesconto::deProdutos($this->itens),
            self::UNICO => CalculoDoDesconto::deServicoUnico($this->servico ?? $this->incompleta(), $this->valorCobrado),
            self::ETAPAS => CalculoDoDesconto::deEtapas(
                $this->servico ?? $this->incompleta(),
                count($this->etapas->datas ?? []),
                (float) ($this->etapas->valor_total ?? 0),
            ),
            default => $this->incompleta(),
        };
    }

    public function foto(CalculoDoDesconto $calculo): FotoDaVenda
    {
        return match ($this->tipo) {
            self::PRODUTO => FotoDaVenda::deProdutos($this->empresaId, $this->clienteId, $calculo, $this->pagamento, $this->data),
            self::UNICO => FotoDaVenda::deServicoUnico($this->empresaId, $this->agendamento ?? $this->incompleta(), $calculo, $this->pagamento),
            self::ETAPAS => FotoDaVenda::deEtapas($this->empresaId, $this->etapas ?? $this->incompleta(), $calculo, $this->pagamento),
            default => $this->incompleta(),
        };
    }

    private function incompleta(): never
    {
        throw new LogicException("Venda do tipo \"{$this->tipo}\" sem os dados para calcular o desconto.");
    }
}
