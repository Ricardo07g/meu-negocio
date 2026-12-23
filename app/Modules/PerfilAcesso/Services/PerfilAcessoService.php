<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Services;

use App\Exceptions\NegocioException;
use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\AvisosDeSeguranca;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

class PerfilAcessoService
{
    public function __construct(
        private AvisosDeSeguranca $avisos,
    ) {}

    /**
     * Grupos de permissao na ordem do menu lateral, com o nome que a pessoa ve no menu: quem monta
     * um perfil reconhece "Contas a receber", nao o prefixo tecnico `pagamento`. Cada entrada:
     * prefixo => [rotulo, icone Feather, o que o grupo libera]. Prefixo novo sem entrada cai no fim,
     * com o nome derivado do prefixo.
     */
    private const GRUPOS = [
        'agendamento' => ['Agenda e vendas', 'feather-calendar', 'Agenda, agendamentos e vendas (de serviço e de produto).'],
        'desconto' => ['Aprovação de desconto', 'feather-percent', 'Aprovar os pedidos de desconto dos outros, até o limite deste perfil.'],
        'cliente' => ['Clientes', 'feather-users', 'Cadastro e carteira de clientes.'],
        'servico' => ['Serviços', 'feather-briefcase', 'Cadastro de serviços.'],
        'produto' => ['Produtos', 'feather-package', 'Cadastro de produtos e de categorias de produto.'],
        'pagamento' => ['Contas a receber', 'feather-dollar-sign', 'Títulos e parcelas a receber, recebimento e renegociação.'],
        'despesa' => ['Contas a pagar', 'feather-trending-down', 'Despesas e parcelas a pagar.'],
        'categoria_despesa' => ['Categorias de despesa', 'feather-tag', 'Cadastro das categorias de despesa.'],
        'financeiro' => ['Caixa e recebimentos', 'feather-inbox', 'Caixa do dia (abrir, sangria, reforço, fechar), recebimentos por período e números do painel.'],
        'conta' => ['Contas financeiras', 'feather-layers', 'Contas (caixa, banco), saldo da gaveta e extrato.'],
        'forma_pagamento' => ['Formas de pagamento', 'feather-credit-card', 'Formas de pagamento e taxas da maquininha.'],
        'movimento_estoque' => ['Estoque', 'feather-repeat', 'Movimentações de estoque (entrada, saída e ajuste).'],
        'ia' => ['Análise por IA', 'feather-cpu', 'Leitura da carteira de clientes por IA.'],
        'usuario' => ['Usuários', 'feather-user', 'Equipe: quem entra no sistema.'],
        'papel' => ['Perfis de acesso', 'feather-shield', 'Perfis de acesso e suas permissões.'],
        'empresa' => ['Empresas', 'feather-home', 'Cadastro e expediente das unidades.'],
    ];

    /** Rotulo e ordem das acoes (parte apos o "."). */
    private const ACOES = [
        'ver' => 'Visualizar',
        'criar' => 'Criar',
        'editar' => 'Editar',
        'cancelar' => 'Cancelar',
        'excluir' => 'Excluir',
        'aprovar' => 'Aprovar',
        'forcar_horario' => 'Encaixar fora do expediente',
        'analisar' => 'Pedir nova análise',
    ];

    public function listar(): EloquentCollection
    {
        return PerfilAcesso::with('permissions')->get();
    }

    /**
     * Todas as permissoes do catalogo, agrupadas para o formulario do perfil.
     *
     * Estrutura de cada item: ['modulo', 'icone', 'label', 'descricao', 'permissoes' => [['id', 'name', 'rotulo'], ...]].
     */
    public function permissoesAgrupadas(): Collection
    {
        return $this->agrupar(Permissao::all());
    }

    /**
     * Agrupa permissoes pelo prefixo antes do primeiro ponto ("cliente.criar" -> "cliente"), na
     * ordem do menu e com as acoes em ordem fixa (ver, criar, editar...). Usado pelo formulario e
     * pela tela de detalhe do perfil, para as duas falarem a mesma lingua.
     *
     * @param  iterable<Permissao>  $permissoes
     */
    public function agrupar(iterable $permissoes): Collection
    {
        $ordemGrupo = array_flip(array_keys(self::GRUPOS));
        $ordemAcao = array_flip(array_keys(self::ACOES));

        return collect($permissoes)
            ->groupBy(fn (Permissao $p) => explode('.', $p->name)[0])
            ->sortBy(fn ($perms, string $modulo) => [$ordemGrupo[$modulo] ?? PHP_INT_MAX, $modulo])
            ->map(function ($perms, string $modulo) use ($ordemAcao) {
                [$label, $icone, $descricao] = self::GRUPOS[$modulo]
                    ?? [ucfirst(str_replace('_', ' ', $modulo)), 'feather-circle', null];

                return [
                    'modulo' => $modulo,
                    'icone' => $icone,
                    'label' => $label,
                    'descricao' => $descricao,
                    'permissoes' => $perms
                        ->sortBy(fn (Permissao $p) => [$ordemAcao[explode('.', $p->name)[1] ?? ''] ?? PHP_INT_MAX, $p->name])
                        ->map(function (Permissao $p) {
                            $acao = explode('.', $p->name)[1] ?? $p->name;

                            return [
                                'id' => $p->id,
                                'name' => $p->name,
                                'rotulo' => self::ACOES[$acao] ?? ucfirst(str_replace('_', ' ', $acao)),
                            ];
                        })->values(),
                ];
            });
    }

    /** O perfil nasce na rede informada (a do usuario logado, resolvida pelo controller). */
    public function criar(int $redeId, string $nome, array $permissoes = [], float $limiteDesconto = 0.0): PerfilAcesso
    {
        $perfil = PerfilAcesso::create([
            'name' => $nome,
            'guard_name' => 'web',
            'rede_id' => $redeId,
            'limite_desconto' => round($limiteDesconto, 2),
        ]);
        $perfil->syncPermissions($permissoes);

        activity('alteracoes')
            ->performedOn($perfil)
            ->causedBy(auth()->user())
            ->withProperties([
                'nome' => $perfil->name,
                'permissoes' => $this->nomesDasPermissoes($perfil),
                'limite_desconto' => (float) $perfil->limite_desconto,
            ])
            ->log(DescricaoAtividade::CriouPerfilDeAcesso->value);

        return $perfil;
    }

    /**
     * `$limiteDesconto` nulo = nao mexe no limite (quem pode mudar e o controller que decide).
     */
    public function atualizar(PerfilAcesso $perfil, string $nome, array $permissoes = [], ?float $limiteDesconto = null): PerfilAcesso
    {
        if ($perfil->rede_id === null) {
            throw new NegocioException('O perfil Admin não pode ser editado.');
        }

        $nomeAntes = $perfil->name;
        $limiteAntes = (float) $perfil->limite_desconto;
        $antes = $this->nomesDasPermissoes($perfil);

        $perfil->update(['name' => $nome] + ($limiteDesconto === null ? [] : ['limite_desconto' => round($limiteDesconto, 2)]));
        $limiteDepois = (float) $perfil->limite_desconto;
        $perfil->syncPermissions($permissoes);

        $depois = $this->nomesDasPermissoes($perfil->refresh());
        $adicionadas = array_values(array_diff($depois, $antes));
        $removidas = array_values(array_diff($antes, $depois));

        $limiteMudou = $limiteAntes !== $limiteDepois;

        if ($nomeAntes !== $perfil->name || $adicionadas !== [] || $removidas !== [] || $limiteMudou) {
            $propriedades = [];

            if ($nomeAntes !== $perfil->name) {
                $propriedades['nome'] = ['antes' => $nomeAntes, 'depois' => $perfil->name];
            }

            if ($limiteMudou) {
                $propriedades['limite_desconto'] = ['antes' => $limiteAntes, 'depois' => $limiteDepois];
            }

            activity('alteracoes')
                ->performedOn($perfil)
                ->causedBy(auth()->user())
                ->withProperties($propriedades + [
                    'permissoes_adicionadas' => $adicionadas,
                    'permissoes_removidas' => $removidas,
                ])
                ->log(DescricaoAtividade::AlterouPerfilDeAcesso->value);
        }

        if ($adicionadas !== [] || $removidas !== []) {
            $this->avisos->avisarAdminsDaRede((int) $perfil->rede_id, TipoAviso::PermissaoAlterada, [
                'link' => route('perfis-acesso.edit', $perfil),
            ], excetoUsuarioId: auth()->id() ? (int) auth()->id() : null);
        }

        return $perfil->fresh();
    }

    public function excluir(PerfilAcesso $perfil): void
    {
        if ($perfil->rede_id === null) {
            throw new NegocioException('O perfil Admin não pode ser excluído.');
        }

        if ($perfil->users()->count() > 0) {
            throw new NegocioException('Este perfil possui usuários vinculados. Remova-os antes de excluir.');
        }

        $propriedades = ['nome' => $perfil->name, 'permissoes' => $this->nomesDasPermissoes($perfil)];

        $perfil->delete();

        activity('alteracoes')
            ->performedOn($perfil)
            ->causedBy(auth()->user())
            ->withProperties($propriedades)
            ->log(DescricaoAtividade::ExcluiuPerfilDeAcesso->value);
    }

    /** @return list<string> */
    private function nomesDasPermissoes(PerfilAcesso $perfil): array
    {
        return $perfil->permissions()->pluck('name')->sort()->values()->all();
    }
}
