<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Enums\TipoFormaPagamento;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Produto\Models\Produto;
use App\Modules\Servico\Models\Servico;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use Database\Factories\{ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * Cenario da aprovacao de desconto (ADR-0040): uma loja com vendedor (5%), gerente que aprova (10%)
 * e o Admin; e os formularios de venda como a tela os envia. A venda padrao custa R$ 230,00 na
 * tabela e sai por R$ 210,00 (8,70%): passa do vendedor e cabe no gerente.
 */
trait PedeDesconto
{
    use CriaTenant;

    /** @var array{rede: Rede, empresa: Empresa, usuario: Usuario} */
    protected array $loja;

    protected Usuario $vendedor;

    protected Usuario $gerente;

    protected Produto $shampoo;

    protected Produto $mascara;

    protected Cliente $cliente;

    protected function montarLoja(): void
    {
        $this->loja = $this->criarRede();
        $this->vendedor = $this->pessoa('Vendedor', 5, ['agendamento.ver', 'agendamento.criar', 'agendamento.editar', 'agendamento.cancelar']);
        $this->gerente = $this->pessoa('Gerente', 10, ['agendamento.ver', 'agendamento.criar', 'desconto.aprovar']);
        $this->shampoo = ProdutoFactory::new()->create(['rede_id' => $this->loja['rede']->id, 'nome' => 'Shampoo', 'valor_venda' => 100, 'quantidade' => 10]);
        $this->mascara = ProdutoFactory::new()->create(['rede_id' => $this->loja['rede']->id, 'nome' => 'Mascara', 'valor_venda' => 30, 'quantidade' => 10]);
        $this->cliente = ClienteFactory::new()->create(['rede_id' => $this->loja['rede']->id, 'nome' => 'Maria Souza']);
    }

    /** @param list<string> $permissoes */
    protected function pessoa(string $perfil, float $limite, array $permissoes, ?Empresa $empresa = null, ?Rede $rede = null): Usuario
    {
        $rede ??= $this->loja['rede'];
        $role = $this->garantirRole($perfil, $rede);
        $role->syncPermissions($permissoes);
        $role->forceFill(['limite_desconto' => $limite])->save();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->criarUsuarioComum($rede, $empresa ?? $this->loja['empresa'], $perfil);
    }

    /** @param list<int>|null $empresas unidades acessiveis (padrao: a da pessoa) */
    protected function entrarComo(Usuario $usuario, ?array $empresas = null): void
    {
        $this->actingAs($usuario->fresh());
        session()->forget(['empresa_contexto_atual']);
        session(['empresas_atuais' => $empresas ?? [$usuario->empresa_id]]);
    }

    protected function forma(TipoFormaPagamento $tipo = TipoFormaPagamento::Pix): int
    {
        return $this->formaPagamento($this->loja['rede'], $tipo)->id;
    }

    /**
     * @param  array<string, mixed>  $mudancas
     * @return array<string, mixed>
     */
    protected function vendaDeProduto(array $mudancas = []): array
    {
        return array_replace([
            'tipo_venda' => 'produto',
            'cliente_id' => $this->cliente->id,
            'itens' => [
                ['produto_id' => $this->shampoo->id, 'quantidade' => 2, 'valor_cobrado' => 90],
                ['produto_id' => $this->mascara->id, 'quantidade' => 1, 'valor_cobrado' => 30],
            ],
            'recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 210]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ], $mudancas);
    }

    /**
     * Servico de R$ 100,00 por R$ 90,00 (10%).
     *
     * @param  array<string, mixed>  $mudancas
     * @return array<string, mixed>
     */
    protected function vendaDeServicoUnico(array $mudancas = [], ?Servico $servico = null): array
    {
        $servico ??= ServicoFactory::new()->create(['rede_id' => $this->loja['rede']->id, 'valor' => 100, 'duracao' => 30]);

        return array_replace([
            'tipo_venda' => 'servico',
            'cliente_id' => $this->cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->loja['usuario']->id,
            'data' => now()->addDays(2)->format('Y-m-d'),
            'horario' => '10:00',
            'valor_cobrado' => 90,
            'recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 90]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ], $mudancas);
    }

    /**
     * Pacote de 2 sessoes de R$ 200,00 por R$ 180,00 (10%).
     *
     * @param  array<string, mixed>  $mudancas
     * @return array<string, mixed>
     */
    protected function vendaDeEtapas(array $mudancas = []): array
    {
        $servico = ServicoFactory::new()->create([
            'rede_id' => $this->loja['rede']->id, 'tipo' => 'etapas', 'qtd_etapas' => 2, 'valor' => 200, 'duracao' => 30,
        ]);

        return array_replace([
            'tipo_venda' => 'servico',
            'cliente_id' => $this->cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $this->loja['usuario']->id,
            'valor_total' => 180,
            'horario' => '10:00',
            'datas' => [now()->addDays(2)->format('Y-m-d'), now()->addDays(9)->format('Y-m-d')],
            'recebimentos' => [['forma_pagamento_id' => $this->forma(), 'valor' => 180]],
            'mes_referencia' => now()->startOfMonth()->format('Y-m-d'),
        ], $mudancas);
    }

    /** @param array<string, mixed>|null $venda */
    protected function pedirAprovacao(?array $venda = null, ?string $motivo = 'Cliente antiga, compra todo mes'): TestResponse
    {
        return $this->postJson(route('vendas.aprovacao.pedir'), ($venda ?? $this->vendaDeProduto()) + ['motivo' => $motivo]);
    }

    /** @param array<string, mixed>|null $venda */
    protected function pedidoDoVendedor(?array $venda = null): AprovacaoDeDesconto
    {
        $this->entrarComo($this->vendedor);
        $id = $this->pedirAprovacao($venda)->assertCreated()->json('id');

        return $this->pedido((int) $id);
    }

    /**
     * O caminho inteiro pelas rotas: o vendedor pede, o gerente aprova e o vendedor salva. Volta com
     * o vendedor logado.
     *
     * @param  array<string, mixed>|null  $venda
     */
    protected function vendaAprovada(?array $venda = null): AprovacaoDeDesconto
    {
        $venda ??= $this->vendaDeProduto();
        $pedido = $this->pedidoDoVendedor($venda);
        $this->entrarComo($this->gerente);
        $this->post(route('aprovacoes-desconto.aprovar', $pedido->id))->assertSessionHas('sucesso');
        $this->entrarComo($this->vendedor);
        $this->post(route('vendas.store'), $venda + ['aprovacao_id' => $pedido->id])->assertSessionHas('sucesso');

        return $pedido->refresh();
    }

    protected function pedido(int $id): AprovacaoDeDesconto
    {
        return AprovacaoDeDesconto::withoutGlobalScopes()->findOrFail($id);
    }
}
