<?php

declare(strict_types=1);

namespace App\Modules\Venda\Services;

use App\Enums\SituacaoAprovacaoDesconto as Situacao;
use App\Exceptions\{DescontoDentroDoLimiteException, NegocioException};
use App\Modules\Agenda\Actions\VerificarDisponibilidadeAction;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Servico\Models\Servico;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Actions\VenderEtapasAction;
use App\Modules\Venda\DTOs\AprovacaoInformada;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use App\Modules\Venda\Support\{AprovacaoLiberada, FotoDaVenda, LeitorDaVenda, VendaLida};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\{DB, Gate};

/**
 * O pedido de aprovacao de desconto, do comeco ao fim (ADR-0040). Toda mudanca de situacao passa por
 * `mudar()`, um UPDATE que so vale se o pedido ainda estiver na situacao esperada: dois cliques, duas
 * abas ou dois gerentes ao mesmo tempo nunca decidem duas vezes.
 */
class AprovacoesDeDesconto
{
    /** Pedido sem resposta e aprovacao sem uso: os dois valem 15 minutos. */
    public const MINUTOS = 15;

    public const MOTIVO_MAX = 300;

    public function __construct(
        private LeitorDaVenda $leitor,
        private VerificarDisponibilidadeAction $disponibilidade,
        private VenderEtapasAction $venderEtapas,
    ) {}

    // ── Do vendedor ───────────────────────────────────────────────────────

    /**
     * Pede a aprovacao desta venda. Confere antes o que a gravacao recusaria (caixa, horario), para
     * ninguem esperar 15 minutos por uma venda que nao vai gravar. Pedir de novo cancela o anterior.
     *
     * @param  array<string, mixed>  $formulario  o formulario validado, para devolver a tela preenchida
     *
     * @throws NegocioException
     */
    public function pedir(Usuario $vendedor, VendaLida $venda, string $motivo, array $formulario): AprovacaoDeDesconto
    {
        $limite = $vendedor->limiteDeDesconto();
        $calculo = $venda->calculo();

        if ($limite === null || ! $calculo->excede($limite)) {
            throw new DescontoDentroDoLimiteException($limite);
        }

        $this->leitor->exigirCaixaAberto($venda);
        $this->exigirHorarioLivre($venda, (bool) $vendedor->can('agendamento.forcar_horario'));

        $foto = $venda->foto($calculo);

        return DB::transaction(function () use ($vendedor, $venda, $motivo, $formulario, $limite, $calculo, $foto): AprovacaoDeDesconto {
            // Serializa os pedidos da mesma pessoa (duplo clique, duas abas): um vivo por vendedor.
            Usuario::withoutGlobalScopes()->whereKey($vendedor->getKey())->lockForUpdate()->first();

            if ($anterior = $this->vivaDe($vendedor)) {
                $this->cancelar($anterior, $vendedor);
            }

            $agora = now();
            $pedido = new AprovacaoDeDesconto;
            $pedido->forceFill([
                'rede_id' => $vendedor->rede_id,
                'empresa_id' => $venda->empresaId,
                'solicitante_id' => $vendedor->getKey(),
                'tipo' => $venda->tipo,
                'foto' => $foto->dados(),
                'impressao' => $foto->impressao(),
                'formulario' => $formulario,
                'valor_tabela' => $calculo->tabela(),
                'valor_cobrado' => $calculo->cobrado(),
                'percentual' => $calculo->percentual(),
                'limite_solicitante' => $limite,
                'motivo' => $motivo,
                'situacao' => Situacao::Pendente,
                'pedido_em' => $agora,
                'expira_em' => $agora->copy()->addMinutes(self::MINUTOS),
            ])->save();

            $this->registrar(DescricaoAtividade::PediuAprovacaoDeDesconto, $pedido, $vendedor, [
                'motivo' => $motivo, 'limite' => $limite,
            ]);

            return $pedido;
        });
    }

    /**
     * O vendedor desiste (ou vai editar a venda); devolve se cancelou. Pedido que ja nao vive fica como
     * esta. Com `$seAinda`, so cancela o que a tela dele mostrava: decidido nesse meio tempo, a resposta
     * nao se perde — quem chama le a situacao nova no proprio pedido.
     */
    public function cancelar(AprovacaoDeDesconto $pedido, Usuario $vendedor, ?string $motivo = null, ?Situacao $seAinda = null): bool
    {
        return DB::transaction(function () use ($pedido, $vendedor, $motivo, $seAinda): bool {
            $cancelou = $this->mudar($pedido, $seAinda === null ? Situacao::vivas() : [$seAinda], ['situacao' => Situacao::Cancelado]);

            if ($cancelou) {
                $this->registrar(DescricaoAtividade::CancelouPedidoDeDesconto, $pedido, $vendedor, array_filter(['motivo' => $motivo]));
            }

            return $cancelou;
        });
    }

    /** O pedido em aberto (pendente, ou aprovado e ainda nao usado) desta pessoa. */
    public function vivaDe(Usuario $vendedor): ?AprovacaoDeDesconto
    {
        $doVendedor = fn (): Builder => $this->daRede((int) $vendedor->rede_id)->where('solicitante_id', $vendedor->getKey());
        $this->registrarVencimentos($doVendedor());

        return $doVendedor()->whereIn('situacao', $this->valores(Situacao::vivas()))->latest('id')->first();
    }

    /** O pedido `$id` desta pessoa, com o vencimento em dia. De qualquer outra pessoa: 404. */
    public function doSolicitante(Usuario $vendedor, int $id): AprovacaoDeDesconto
    {
        $doPedido = fn (): Builder => $this->daRede((int) $vendedor->rede_id)->where('solicitante_id', $vendedor->getKey())->whereKey($id);
        $this->registrarVencimentos($doPedido());

        return $doPedido()->with('aprovador')->firstOrFail();
    }

    // ── Ao gravar a venda ─────────────────────────────────────────────────

    /**
     * A aprovacao informada libera ESTA venda? Roda ANTES da transacao da venda: assim a venda
     * diferente derruba a aprovacao de verdade (dentro dela, o rollback a devolveria).
     *
     * @throws NegocioException
     */
    public function conferir(AprovacaoInformada $informada, FotoDaVenda $foto, Usuario $vendedor): AprovacaoLiberada
    {
        $pedido = $this->informada($informada, $vendedor);

        if ($pedido === null) {
            throw new NegocioException('Aprovação não encontrada para esta venda.');
        }

        if ($pedido->situacao !== Situacao::Aprovado) {
            throw new NegocioException($this->porQueNaoVale($pedido));
        }

        if (! hash_equals($pedido->impressao, $foto->impressao())) {
            $mensagem = $foto->soMudouATabela($pedido->foto)
                ? 'Os preços do cadastro mudaram depois do pedido. Peça a aprovação de novo.'
                : 'A venda mudou depois da aprovação. Peça a aprovação de novo.';

            $this->cancelar($pedido, $vendedor, $mensagem);

            throw new NegocioException($mensagem);
        }

        return new AprovacaoLiberada($pedido);
    }

    /**
     * A venda cabe no limite de quem vende, mas o formulario traz uma aprovacao. Se ela e DESTA venda (o
     * limite subiu, ou o preco do cadastro caiu, depois do pedido), encerra-se junto com ela: viva, a
     * proxima tela reabriria a mesma venda, pronta para gravar de novo. De outra venda, `null`: segue
     * valendo para a dela.
     *
     * @throws NegocioException a aprovacao desta venda ja foi usada (o mesmo formulario, enviado de novo)
     */
    public function dentroDoLimite(AprovacaoInformada $informada, FotoDaVenda $foto, Usuario $vendedor): ?AprovacaoLiberada
    {
        $pedido = $this->informada($informada, $vendedor);

        if ($pedido === null) {
            return null;
        }

        $identica = hash_equals($pedido->impressao, $foto->impressao());

        if ($identica && $pedido->situacao === Situacao::Usado) {
            throw new NegocioException($this->porQueNaoVale($pedido));
        }

        if ($pedido->situacao !== Situacao::Aprovado || (! $identica && ! $foto->soMudouATabela($pedido->foto))) {
            return null;
        }

        return new AprovacaoLiberada($pedido, gasta: $identica);
    }

    /** O pedido que o formulario diz ter: desta pessoa e desta unidade, com o vencimento em dia. */
    private function informada(AprovacaoInformada $informada, Usuario $vendedor): ?AprovacaoDeDesconto
    {
        $dela = fn (): Builder => $this->daRede((int) $vendedor->rede_id)
            ->where('solicitante_id', $vendedor->getKey())
            ->where('empresa_id', $informada->empresaId)
            ->whereKey($informada->id);

        $this->registrarVencimentos($dela());

        return $dela()->first();
    }

    /**
     * Gasta a aprovacao, DENTRO da transacao da venda e antes de criar qualquer coisa: de dois envios
     * ao mesmo tempo, o segundo espera este UPDATE e e recusado; se a venda falhar, o rollback devolve
     * a aprovacao.
     *
     * @throws NegocioException
     */
    public function usar(AprovacaoDeDesconto $pedido): void
    {
        $impressao = $pedido->impressao;

        $usou = $this->mudar(
            $pedido,
            [Situacao::Aprovado],
            ['situacao' => Situacao::Usado, 'usado_em' => now()],
            fn (Builder $q) => $q->whereNull('usado_em')->where('expira_em', '>', now())->where('impressao', $impressao),
        );

        if (! $usou) {
            throw new NegocioException($this->porQueNaoVale($pedido));
        }
    }

    /**
     * Encerra, DENTRO da transacao da venda, a aprovacao que ela deixou de precisar. Como em `usar()`,
     * de dois envios ao mesmo tempo o segundo e recusado.
     *
     * @throws NegocioException
     */
    public function dispensar(AprovacaoDeDesconto $pedido): void
    {
        if (! $this->cancelar($pedido, $pedido->solicitante, 'A venda foi salva dentro do limite, sem precisar da aprovação.', Situacao::Aprovado)) {
            throw new NegocioException($this->porQueNaoVale($pedido));
        }
    }

    /** Liga a aprovacao gasta ao titulo que nasceu dela, na mesma transacao. */
    public function vincular(AprovacaoDeDesconto $pedido, Pagamento $titulo): void
    {
        if ((int) $titulo->empresa_id !== (int) $pedido->empresa_id) {
            throw new NegocioException('Aprovação não encontrada para esta venda.');
        }

        $this->daRede((int) $pedido->rede_id)->whereKey($pedido->getKey())->update(['pagamento_id' => $titulo->getKey()]);
        $pedido->refresh();
        $this->registrar(DescricaoAtividade::UsouAprovacaoDeDesconto, $pedido, $pedido->solicitante, ['pagamento_id' => $titulo->getKey()]);
    }

    private function porQueNaoVale(AprovacaoDeDesconto $pedido): string
    {
        return match (true) {
            $pedido->situacao === Situacao::Usado => 'Esta aprovação já foi usada em outra venda.',
            $pedido->situacao === Situacao::Vencido,
            $pedido->situacao === Situacao::Aprovado && ! $pedido->viva() => 'A aprovação venceu. Peça de novo.',
            default => 'Este desconto não está aprovado.',
        };
    }

    // ── De quem aprova ────────────────────────────────────────────────────

    /**
     * O que esta pessoa pode ver: pedidos das unidades dela que cabem no teto dela, nunca os
     * proprios, mais o que ela mesma decidiu. O Admin ve a rede toda.
     *
     * @return Builder<AprovacaoDeDesconto>
     */
    public function alcancadasPor(Usuario $usuario): Builder
    {
        $consulta = $this->dasUnidadesDe($usuario)->where('solicitante_id', '!=', $usuario->getKey());

        if ($usuario->cannot('viewAny', AprovacaoDeDesconto::class)) {
            return $consulta->whereRaw('1 = 0');
        }

        $teto = $usuario->tetoDeAprovacaoDeDesconto();

        if ($teto === null) {
            return $consulta;
        }

        return $consulta->where(fn (Builder $q) => $q
            // A mesma conta exata de `cabeNoTeto`, em numeric do Postgres (nunca pelo percentual arredondado).
            ->when($teto > 0, fn (Builder $c) => $c->whereRaw('(valor_tabela - valor_cobrado) * 100 <= ?::numeric * valor_tabela', [number_format($teto, 2, '.', '')]))
            ->orWhere('aprovador_id', $usuario->getKey()));
    }

    /** @return Builder<AprovacaoDeDesconto> os que esperam a decisao desta pessoa agora */
    public function pendentesPara(Usuario $usuario): Builder
    {
        $this->registrarVencimentos($this->daRede((int) $usuario->rede_id));

        // Quem saiu do sistema depois de pedir nao vai salvar a venda: o pedido nao ocupa ninguem.
        return $this->alcancadasPor($usuario)
            ->where('situacao', Situacao::Pendente->value)
            ->whereHas('solicitante', fn (Builder $q) => $q->withoutGlobalScopes()
                ->where('ativo', true)->whereNull('suspenso_em')->whereNull('deleted_at'));
    }

    /** @return Builder<AprovacaoDeDesconto> */
    public function historicoPara(Usuario $usuario): Builder
    {
        return $this->alcancadasPor($usuario)->where('situacao', '!=', Situacao::Pendente->value);
    }

    /** O pedido `$id` numa unidade desta pessoa (404 fora dela). O que ela pode fazer com ele e da Policy. */
    public function encontrarPara(Usuario $usuario, int $id): AprovacaoDeDesconto
    {
        $this->registrarVencimentos($this->dasUnidadesDe($usuario)->whereKey($id));

        return $this->dasUnidadesDe($usuario)->whereKey($id)->firstOrFail();
    }

    /** @throws NegocioException */
    public function aprovar(AprovacaoDeDesconto $pedido, Usuario $quem): void
    {
        Gate::forUser($quem)->authorize('aprovar', $pedido);

        $this->decidir($pedido, $quem, DescricaoAtividade::AprovouDesconto, [
            'situacao' => Situacao::Aprovado,
            // Prazo novo: o vendedor precisa de tempo para salvar, mesmo aprovado no ultimo minuto.
            'expira_em' => now()->addMinutes(self::MINUTOS),
        ]);
    }

    /** @throws NegocioException */
    public function recusar(AprovacaoDeDesconto $pedido, Usuario $quem, string $motivo): void
    {
        Gate::forUser($quem)->authorize('recusar', $pedido);

        $this->decidir($pedido, $quem, DescricaoAtividade::RecusouDesconto, [
            'situacao' => Situacao::Recusado,
            'motivo_recusa' => $motivo,
        ], ['motivo' => $motivo]);
    }

    /**
     * @param  array<string, mixed>  $para
     * @param  array<string, mixed>  $naTrilha
     */
    private function decidir(AprovacaoDeDesconto $pedido, Usuario $quem, DescricaoAtividade $descricao, array $para, array $naTrilha = []): void
    {
        if (! $pedido->solicitantePodeVender()) {
            throw new NegocioException('Quem pediu este desconto não usa mais o sistema. O pedido vence sozinho.');
        }

        DB::transaction(function () use ($pedido, $quem, $descricao, $para, $naTrilha): void {
            $decidiu = $this->mudar(
                $pedido,
                [Situacao::Pendente],
                $para + ['aprovador_id' => $quem->getKey(), 'decidido_em' => now()],
                fn (Builder $q) => $q->where('expira_em', '>', now()),
            );

            if (! $decidiu) {
                throw new NegocioException('Este pedido já foi decidido ou venceu. Atualize a página.');
            }

            $this->registrar($descricao, $pedido, $quem, $naTrilha);
        });
    }

    // ── Vencimento ────────────────────────────────────────────────────────

    /**
     * Fecha os pedidos da consulta que passaram do prazo. Nao ha agendador: quem le chama isto antes.
     * Uma linha na trilha por pedido, mesmo com varias leituras ao mesmo tempo.
     *
     * @param  Builder<AprovacaoDeDesconto>  $consulta
     */
    public function registrarVencimentos(Builder $consulta): void
    {
        $vencidos = $consulta
            ->whereIn('situacao', $this->valores(Situacao::vivas()))
            ->where('expira_em', '<=', now())
            ->get();

        foreach ($vencidos as $pedido) {
            DB::transaction(function () use ($pedido): void {
                $antes = $pedido->situacao;

                if ($this->mudar($pedido, [$antes], ['situacao' => Situacao::Vencido], fn (Builder $q) => $q->where('expira_em', '<=', now()))) {
                    $this->registrar(DescricaoAtividade::PedidoDeDescontoVenceu, $pedido, null, ['aprovado' => $antes === Situacao::Aprovado]);
                }
            });
        }
    }

    // ── Interno ───────────────────────────────────────────────────────────

    /**
     * Sem o escopo de unidade de proposito: ele segue o filtro da listagem, e o pedido e da pessoa
     * (ou da alcada dela), nao da tela. A rede e filtrada aqui, explicitamente.
     *
     * @return Builder<AprovacaoDeDesconto>
     */
    private function daRede(int $redeId): Builder
    {
        return AprovacaoDeDesconto::withoutGlobalScope('empresa')->where('aprovacoes_desconto.rede_id', $redeId);
    }

    /** @return Builder<AprovacaoDeDesconto> */
    private function dasUnidadesDe(Usuario $usuario): Builder
    {
        return $this->daRede((int) $usuario->rede_id)
            ->when(! $usuario->ehAdminDoSistema(), fn (Builder $q) => $q->whereIn('aprovacoes_desconto.empresa_id', $usuario->empresas()->select('empresas.id')));
    }

    /**
     * Muda a situacao so se o pedido ainda estiver numa das esperadas; devolve se mudou. Quem deixa
     * de viver perde o formulario guardado.
     *
     * @param  list<Situacao>  $de
     * @param  array<string, mixed>  $para
     * @param  (callable(Builder<AprovacaoDeDesconto>): mixed)|null  $condicao
     */
    private function mudar(AprovacaoDeDesconto $pedido, array $de, array $para, ?callable $condicao = null): bool
    {
        $nova = $para['situacao'];

        if ($nova instanceof Situacao && ! $nova->viva()) {
            $para['formulario'] = null;
        }

        $consulta = $this->daRede((int) $pedido->rede_id)->whereKey($pedido->getKey())->whereIn('situacao', $this->valores($de));

        if ($condicao !== null) {
            $condicao($consulta);
        }

        $mudou = $consulta->update($para) === 1;
        $pedido->refresh();

        return $mudou;
    }

    /** O horario do servico esta livre, pela mesma regra que a gravacao usa. */
    private function exigirHorarioLivre(VendaLida $venda, bool $forcar): void
    {
        if ($venda->etapas !== null) {
            $this->venderEtapas->conferirSessoes($venda->etapas, $venda->empresaId, $forcar);

            return;
        }

        if ($venda->agendamento?->inicio === null) {
            return;
        }

        $inicio = $venda->agendamento->inicio;
        $duracao = (int) ($venda->servico ?? Servico::findOrFail($venda->agendamento->servico_id))->duracao;

        $this->disponibilidade->executar(
            empresaId: $venda->empresaId,
            atendenteId: (int) $venda->agendamento->atendente_id,
            inicio: $inicio,
            fim: $inicio->copy()->addMinutes($duracao),
            forcarHorario: $forcar,
        );
    }

    /**
     * @param  list<Situacao>  $situacoes
     * @return list<string>
     */
    private function valores(array $situacoes): array
    {
        return array_map(fn (Situacao $s): string => $s->value, $situacoes);
    }

    /**
     * Sem autor (o vencimento), a linha tambem fica sem a origem: a requisicao e de quem so tinha uma
     * pagina aberta na hora em que o prazo foi lido.
     *
     * @param  array<string, mixed>  $extras
     */
    private function registrar(DescricaoAtividade $descricao, AprovacaoDeDesconto $pedido, ?Usuario $autor, array $extras = []): void
    {
        $registro = activity('alteracoes')->performedOn($pedido);
        $autor === null
            ? $registro->causedByAnonymous()->tap(fn (Atividade $linha) => $linha->semOrigem())
            : $registro->causedBy($autor);

        $registro->withProperties([
            'valor_tabela' => (float) $pedido->valor_tabela,
            'valor_cobrado' => (float) $pedido->valor_cobrado,
            'percentual' => (float) $pedido->percentual,
        ] + $extras)->log($descricao->value);
    }
}
