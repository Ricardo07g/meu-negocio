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

    /** Icone Feather por modulo (prefixo antes do "."). */
    private const ICONES = [
        'rede' => 'feather-globe',
        'empresa' => 'feather-home',
        'usuario' => 'feather-users',
        'cliente' => 'feather-user',
        'servico' => 'feather-briefcase',
        'agendamento' => 'feather-calendar',
        'financeiro' => 'feather-dollar-sign',
        'pagamento' => 'feather-credit-card',
        'despesa' => 'feather-trending-down',
        'categoria_despesa' => 'feather-tag',
        'estoque' => 'feather-archive',
        'produto' => 'feather-package',
        'movimento_estoque' => 'feather-shuffle',
        'papel' => 'feather-shield',
        'plano' => 'feather-award',
    ];

    /** Rotulo amigavel exibido no header de cada card. */
    private const ROTULOS_MODULO = [
        'rede' => 'Rede',
        'empresa' => 'Empresa',
        'usuario' => 'Usuário',
        'cliente' => 'Cliente',
        'servico' => 'Serviço',
        'agendamento' => 'Agendamento',
        'financeiro' => 'Financeiro',
        'pagamento' => 'Pagamento',
        'despesa' => 'Despesa',
        'categoria_despesa' => 'Categoria de Despesa',
        'estoque' => 'Estoque',
        'produto' => 'Produto',
        'movimento_estoque' => 'Movimento de Estoque',
        'papel' => 'Perfil de Acesso',
        'plano' => 'Plano',
    ];

    /** Rotulo amigavel da acao (parte apos o "."). */
    private const ROTULOS_ACAO = [
        'ver' => 'Visualizar',
        'criar' => 'Criar',
        'editar' => 'Editar',
        'excluir' => 'Excluir',
        'cancelar' => 'Cancelar',
        'relatorio' => 'Relatório',
        'configurar' => 'Configurar',
        'cobranca' => 'Cobrança',
        'alterar' => 'Alterar',
    ];

    public function listar(): EloquentCollection
    {
        return PerfilAcesso::with('permissions')->get();
    }

    /**
     * Retorna as permissoes agrupadas pelo prefixo antes do primeiro ponto
     * (ex.: "cliente.criar" -> grupo "cliente"), enriquecidas com metadados
     * para a UI (icone Feather, rotulo amigavel do modulo, rotulo da acao).
     *
     * Estrutura de cada item: ['modulo', 'icone', 'label', 'permissoes' => [['id', 'name', 'rotulo'], ...]].
     */
    public function permissoesAgrupadas(): Collection
    {
        return Permissao::orderBy('name')->get()
            ->groupBy(fn (Permissao $p) => explode('.', $p->name)[0])
            ->map(function ($perms, $modulo) {
                return [
                    'modulo' => $modulo,
                    'icone' => self::ICONES[$modulo] ?? 'feather-circle',
                    'label' => self::ROTULOS_MODULO[$modulo] ?? ucfirst(str_replace('_', ' ', $modulo)),
                    'permissoes' => $perms->map(function (Permissao $p) {
                        $acao = explode('.', $p->name)[1] ?? $p->name;

                        return [
                            'id' => $p->id,
                            'name' => $p->name,
                            'rotulo' => self::ROTULOS_ACAO[$acao] ?? ucfirst(str_replace('_', ' ', $acao)),
                        ];
                    })->values(),
                ];
            });
    }

    /** O perfil nasce na rede informada (a do usuario logado, resolvida pelo controller). */
    public function criar(int $redeId, string $nome, array $permissoes = []): PerfilAcesso
    {
        $perfil = PerfilAcesso::create(['name' => $nome, 'guard_name' => 'web', 'rede_id' => $redeId]);
        $perfil->syncPermissions($permissoes);

        activity('alteracoes')
            ->performedOn($perfil)
            ->causedBy(auth()->user())
            ->withProperties(['nome' => $perfil->name, 'permissoes' => $this->nomesDasPermissoes($perfil)])
            ->log(DescricaoAtividade::CriouPerfilDeAcesso->value);

        return $perfil;
    }

    public function atualizar(PerfilAcesso $perfil, string $nome, array $permissoes = []): PerfilAcesso
    {
        if ($perfil->rede_id === null) {
            throw new NegocioException('O perfil Admin não pode ser editado.');
        }

        $nomeAntes = $perfil->name;
        $antes = $this->nomesDasPermissoes($perfil);

        $perfil->update(['name' => $nome]);
        $perfil->syncPermissions($permissoes);

        $depois = $this->nomesDasPermissoes($perfil->refresh());
        $adicionadas = array_values(array_diff($depois, $antes));
        $removidas = array_values(array_diff($antes, $depois));

        if ($nomeAntes !== $perfil->name || $adicionadas !== [] || $removidas !== []) {
            $propriedades = [];

            if ($nomeAntes !== $perfil->name) {
                $propriedades['nome'] = ['antes' => $nomeAntes, 'depois' => $perfil->name];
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
