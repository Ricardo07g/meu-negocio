<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Caixa\Models\{BaixaDespesa, Caixa};
use App\Modules\Despesa\Models\Despesa;
use App\Modules\Estoque\Models\MovimentoEstoque;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\{Empresa, HorarioAtendimento, Rede};
use App\Modules\Tenant\Models\Plano;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\{VendaEtapas, VendaProduto};
use Database\Factories\{BaixaPagamentoFactory, DespesaFactory, PagamentoFactory};
use Database\Factories\{CategoriaDespesaFactory, CategoriaProdutoFactory, ClienteFactory, FormaPagamentoFactory, FormaPagamentoTaxaFactory, ParcelaDespesaFactory, ParcelaPagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Hash};
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * O que a trilha de auditoria grava: criar/alterar/excluir dos models de negocio, sempre no log
 * `alteracoes`, com a rede certa — e nunca segredos nem campos tecnicos.
 */
class RegistroDeAlteracoesTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: array<string, mixed>}> [chave, alteracao] */
    public static function modelos(): array
    {
        return [
            'cliente' => ['cliente', ['nome' => 'Novo nome']],
            'servico' => ['servico', ['nome' => 'Novo nome']],
            'produto' => ['produto', ['nome' => 'Novo nome']],
            'categoria de produto' => ['categoria_produto', ['descricao' => 'Nova']],
            'categoria de despesa' => ['categoria_despesa', ['descricao' => 'Nova']],
            'usuario' => ['usuario', ['nome' => 'Novo nome']],
            'empresa' => ['empresa', ['nome' => 'Novo nome']],
            'rede' => ['rede', ['nome' => 'Novo nome']],
            'forma de pagamento' => ['forma_pagamento', ['nome' => 'Novo nome']],
            'taxa da forma de pagamento' => ['taxa', ['taxa_percentual' => 4.5]],
            'parcela de pagamento' => ['parcela_pagamento', ['observacao' => 'obs']],
            'parcela de despesa' => ['parcela_despesa', ['observacao' => 'obs']],
            'baixa de pagamento' => ['baixa_pagamento', ['observacao' => 'obs']],
            'baixa de despesa' => ['baixa_despesa', ['observacao' => 'obs']],
            'horario de atendimento' => ['horario', ['hora_fim' => '19:00']],
        ];
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $a */
    private function criar(string $chave, array $a): Model
    {
        $r = $a['rede']->id;
        $e = $a['empresa']->id;

        return match ($chave) {
            'cliente' => ClienteFactory::new()->create(['rede_id' => $r]),
            'servico' => ServicoFactory::new()->create(['rede_id' => $r]),
            'produto' => ProdutoFactory::new()->create(['rede_id' => $r]),
            'categoria_produto' => CategoriaProdutoFactory::new()->create(['rede_id' => $r]),
            'categoria_despesa' => CategoriaDespesaFactory::new()->create(['rede_id' => $r]),
            'usuario' => $a['usuario'],
            'empresa' => $a['empresa'],
            'rede' => $a['rede'],
            'forma_pagamento' => FormaPagamentoFactory::new()->create(['rede_id' => $r, 'empresa_id' => $e]),
            'taxa' => FormaPagamentoTaxaFactory::new()->create([
                'forma_pagamento_id' => FormaPagamentoFactory::new()->credito()->create(['rede_id' => $r, 'empresa_id' => $e])->id,
            ]),
            'parcela_pagamento' => ParcelaPagamentoFactory::new()->create([
                'pagamento_id' => PagamentoFactory::new()->create(['rede_id' => $r, 'empresa_id' => $e])->id,
            ]),
            'parcela_despesa' => ParcelaDespesaFactory::new()->create([
                'despesa_id' => DespesaFactory::new()->create(['rede_id' => $r, 'empresa_id' => $e])->id,
            ]),
            'baixa_pagamento' => BaixaPagamentoFactory::new()->create([
                'parcela_pagamento_id' => ParcelaPagamentoFactory::new()->create([
                    'pagamento_id' => PagamentoFactory::new()->create(['rede_id' => $r, 'empresa_id' => $e])->id,
                ])->id,
            ]),
            'baixa_despesa' => BaixaDespesa::create([
                'rede_id' => $r,
                'empresa_id' => $e,
                'parcela_despesa_id' => ParcelaDespesaFactory::new()->create([
                    'despesa_id' => DespesaFactory::new()->create(['rede_id' => $r, 'empresa_id' => $e])->id,
                ])->id,
                'valor' => 10,
                'data' => now(),
            ]),
            'horario' => HorarioAtendimento::create([
                'rede_id' => $r,
                'empresa_id' => $e,
                'usuario_id' => $a['usuario']->id,
                'dia_semana' => 1,
                'hora_inicio' => '08:00',
                'hora_fim' => '18:00',
                'ativo' => true,
            ]),
        };
    }

    /** @return Builder<Atividade> */
    private function atividadesDe(Model $modelo, string $evento)
    {
        return Atividade::query()
            ->where('subject_type', $modelo->getMorphClass())
            ->where('subject_id', $modelo->getKey())
            ->where('event', $evento);
    }

    /** @param array<string, mixed> $alteracao */
    #[DataProvider('modelos')]
    public function test_criar_alterar_e_excluir_geram_atividade_na_rede_certa(string $chave, array $alteracao): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $modelo = $this->criar($chave, $a);
        // Usuario/Empresa/Rede ja nasceram dentro de criarRede (antes de qualquer assert).
        $modelo->forceFill($alteracao)->save();
        $modelo->delete();

        foreach (['updated', 'deleted'] as $evento) {
            $atividade = $this->atividadesDe($modelo, $evento)->first();

            $this->assertNotNull($atividade, "Faltou a atividade '{$evento}' de {$chave}.");
            $this->assertSame('alteracoes', $atividade->log_name);
            $this->assertSame($a['rede']->id, $atividade->rede_id);
            $this->assertNotSame($b['rede']->id, $atividade->rede_id);
        }
    }

    /** @param array<string, mixed> $alteracao */
    #[DataProvider('modelos')]
    public function test_criar_gera_atividade_na_rede_certa(string $chave, array $alteracao): void
    {
        $a = $this->criarRede('a');

        $modelo = $this->criar($chave, $a);

        $atividade = $this->atividadesDe($modelo, 'created')->first();
        $this->assertNotNull($atividade, "Faltou a atividade 'created' de {$chave}.");
        $this->assertSame('alteracoes', $atividade->log_name);
        $this->assertSame($a['rede']->id, $atividade->rede_id);
    }

    public function test_trocar_o_plano_da_empresa_fica_registrado(): void
    {
        $a = $this->criarRede('a');
        $gratis = Plano::where('slug', Plano::GRATIS)->firstOrFail();

        $a['empresa']->update(['plano_id' => $gratis->id]);

        $atividade = $this->atividadesDe($a['empresa'], 'updated')->firstOrFail();
        $this->assertSame($gratis->id, $atividade->properties['attributes']['plano_id']);
        $this->assertSame($a['empresa']->id, $atividade->empresa_id);
    }

    public function test_os_models_que_ja_logavam_usam_o_log_alteracoes(): void
    {
        foreach ([Despesa::class, VendaProduto::class, VendaEtapas::class, Caixa::class, Agendamento::class, Pagamento::class, MovimentoEstoque::class] as $classe) {
            $this->assertSame('alteracoes', (new $classe)->getActivitylogOptions()->logName, $classe);
        }
    }

    // --- o que nunca vai para a trilha --------------------------------------------------

    public function test_auditar_usuario_nunca_grava_segredos(): void
    {
        $a = $this->criarRede('a');
        $usuario = $a['usuario'];

        $usuario->forceFill([
            'nome' => 'Outro nome',
            'password' => Hash::make('outra-senha'),
            'remember_token' => 'token-novo',
            'two_factor_secret' => 'segredo-novo',
            'two_factor_recovery_codes' => ['c1', 'c2'],
            'two_factor_confirmed_at' => now(),
            'two_factor_ultimo_passo' => 123,
        ])->save();

        foreach (Atividade::where('subject_type', $usuario->getMorphClass())->where('subject_id', $usuario->id)->get() as $atividade) {
            $props = json_encode($atividade->properties);
            foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_ultimo_passo'] as $campo) {
                $this->assertStringNotContainsString($campo, $props);
            }
        }

        $this->assertSame('Outro nome', $this->atividadesDe($usuario, 'updated')->latest('id')->firstOrFail()->properties['attributes']['nome']);
    }

    public function test_mudar_so_campo_ignorado_nao_gera_linha(): void
    {
        $a = $this->criarRede('a');
        $antes = Atividade::count();

        $a['usuario']->forceFill(['remember_token' => 'x', 'two_factor_ultimo_passo' => 9, 'password' => Hash::make('z')])->save();

        $this->assertSame($antes, Atividade::count());
    }

    /** Confirmar o e-mail ja vira "Confirmou o e-mail" nos acessos: nao e alteracao do cadastro. */
    public function test_confirmacao_do_email_nao_vira_alteracao_do_usuario(): void
    {
        $a = $this->criarRede('a');
        $usuario = $a['usuario'];
        $usuario->forceFill(['email_verified_at' => null])->saveQuietly();
        $antes = $this->atividadesDe($usuario, 'updated')->count();

        $usuario->markEmailAsVerified();

        $this->assertSame($antes, $this->atividadesDe($usuario, 'updated')->count());
    }

    /** Trocar o e-mail zera a confirmacao: a linha fala do e-mail, nao do carimbo da confirmacao. */
    public function test_trocar_o_email_registra_so_o_email(): void
    {
        $a = $this->criarRede('a');
        $usuario = $a['usuario'];
        $antes = $this->atividadesDe($usuario, 'updated')->count();

        $usuario->update(['email' => 'novo-endereco@exemplo.com']);
        $usuario->revalidarEmailSeAlterado();

        $linhas = $this->atividadesDe($usuario, 'updated')->orderBy('id')->get()->slice($antes)->values();
        $this->assertCount(1, $linhas);
        $this->assertSame(['email'], array_keys($linhas->first()->properties['attributes']));
    }

    public function test_quantidade_do_produto_alterada_vira_alteracao_do_produto(): void
    {
        $a = $this->criarRede('a');
        $produto = ProdutoFactory::new()->create(['rede_id' => $a['rede']->id, 'quantidade' => 5]);

        $produto->update(['quantidade' => 3]);

        $linha = $this->atividadesDe($produto, 'updated')->latest('id')->firstOrFail();
        $this->assertSame(3, (int) $linha->properties['attributes']['quantidade']);
    }

    public function test_login_completo_com_dois_fatores_nao_gera_alteracao(): void
    {
        $a = $this->criarRede('a');
        $usuario = $a['usuario'];
        $service = app(DoisFatoresService::class);
        $google2fa = app(Google2FA::class);

        $service->iniciar($usuario);
        $service->confirmar($usuario->fresh(), $google2fa->getCurrentOtp($usuario->fresh()->two_factor_secret));

        // Libera o passo de tempo ja consumido na confirmacao, como se o login fosse mais tarde.
        DB::table('usuarios')->where('id', $usuario->id)->update(['two_factor_ultimo_passo' => null]);
        $antes = DB::table('activity_log')->where('log_name', 'alteracoes')->count();

        $this->post('/login', ['email' => $usuario->email, 'password' => 'password'])
            ->assertRedirect(route('login.dois-fatores'));
        $this->post('/login/dois-fatores', ['codigo' => $google2fa->getCurrentOtp($usuario->fresh()->two_factor_secret)]);

        $this->assertAuthenticatedAs($usuario);
        $this->assertSame($antes, DB::table('activity_log')->where('log_name', 'alteracoes')->count());
    }

    /**
     * Texto com byte que nao e UTF-8 valido chegando nas propriedades da atividade (o banco real
     * recusa grava-lo na coluna do registro de origem, entao a regra e provada pela atividade):
     * a linha da trilha e gravada mesmo assim, com o byte trocado pelo caractere de substituicao.
     */
    public function test_texto_com_utf8_invalido_nao_perde_a_linha_de_alteracao(): void
    {
        $a = $this->criarRede('a');
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id, 'nome' => 'Ana']);

        activity('alteracoes')
            ->performedOn($cliente)
            ->event('updated')
            ->withProperties(['attributes' => ['nome' => "Ana \xC3 Souza"], 'old' => ['nome' => 'Ana']])
            ->log('updated');

        $linha = $this->atividadesDe($cliente, 'updated')->latest('id')->firstOrFail();
        $this->assertSame("Ana \u{FFFD} Souza", $linha->properties['attributes']['nome']);
        $this->assertSame('Ana', $linha->properties['old']['nome']);
    }
}
