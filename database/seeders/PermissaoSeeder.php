<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\PerfilAcesso\Models\{PerfilAcesso, Permissao};
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class PermissaoSeeder extends Seeder
{
    public function run(): void
    {
        // Reset cache
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Catalogo completo de permissoes do sistema. Toda permissao aqui precisa ser consultada por
        // alguma tela ou regra: as que nao liberam nada viram caixas enganosas na tela de Perfis de
        // Acesso. Assinatura e Seguranca nao tem permissao propria — sao do Admin, pelo perfil.
        $permissoes = [
            // Empresa (contratar ou encerrar unidade e ato do operador, fora do tenant)
            'empresa.ver', 'empresa.editar',
            // Usuario
            'usuario.ver', 'usuario.criar', 'usuario.editar', 'usuario.excluir',
            // Cliente
            'cliente.ver', 'cliente.criar', 'cliente.editar', 'cliente.excluir',
            // Servico
            'servico.ver', 'servico.criar', 'servico.editar', 'servico.excluir',
            // Agendamento
            'agendamento.ver', 'agendamento.criar', 'agendamento.editar', 'agendamento.cancelar', 'agendamento.excluir',
            // Encaixe fora do expediente: agendar nao implica poder furar o horario.
            'agendamento.forcar_horario',
            // Aprovar o desconto que outra pessoa pediu, ate o limite do proprio perfil. So o Admin de
            // sistema concede (PerfilAcessoPolicy::alterarPoderSobreDesconto).
            'desconto.aprovar',
            // Caixa e recebimentos (o modulo do caixa do dia; tambem os numeros financeiros do painel)
            'financeiro.ver', 'financeiro.criar', 'financeiro.editar',
            // Contas a receber (o titulo nasce da venda; nao ha criar nem excluir avulso)
            'pagamento.ver', 'pagamento.editar',
            // Despesa
            'despesa.ver', 'despesa.criar', 'despesa.editar', 'despesa.excluir',
            // Categoria de Despesa
            'categoria_despesa.ver', 'categoria_despesa.criar', 'categoria_despesa.editar', 'categoria_despesa.excluir',
            // Forma de Pagamento
            'forma_pagamento.ver', 'forma_pagamento.criar', 'forma_pagamento.editar', 'forma_pagamento.excluir',
            // Conta financeira
            'conta.ver', 'conta.criar', 'conta.editar', 'conta.excluir',
            // Produto
            'produto.ver', 'produto.criar', 'produto.editar', 'produto.excluir',
            // Movimento estoque
            'movimento_estoque.ver', 'movimento_estoque.criar',
            // Perfil de Acesso (slug "papel" mantido por compatibilidade com codigo legado)
            'papel.ver', 'papel.criar', 'papel.editar', 'papel.excluir',
            // Analise por IA — 'analisar' e separada de 'ver' porque gasta cota da unidade:
            // consultar o resultado guardado nao e o mesmo que mandar rodar de novo.
            'ia.ver', 'ia.analisar',
        ];

        foreach ($permissoes as $permissao) {
            Permissao::firstOrCreate(['name' => $permissao, 'guard_name' => 'web']);
        }

        // Apenas o perfil Admin de sistema (rede_id nulo, compartilhado) e seedado, com todas
        // as permissoes. Demais perfis sao criados por cada rede via /perfis-acesso na UI.
        try {
            $admin = PerfilAcesso::admin();
        } catch (ModelNotFoundException) {
            $admin = PerfilAcesso::create(['name' => PerfilAcesso::ADMIN, 'guard_name' => 'web']);
        }

        $admin->syncPermissions($permissoes);

        // Limpar cache para que mudancas em Permissions/Roles sejam refletidas
        // imediatamente em chamadas subsequentes (evita o tipico "cache stale"
        // do Spatie ao seedar e usar can() na mesma request).
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
