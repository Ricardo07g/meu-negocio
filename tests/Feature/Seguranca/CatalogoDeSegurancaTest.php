<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Configuracoes\{CatalogoDeSeguranca, ItemDeSeguranca, NivelDeSeguranca};
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Mail\AvisoDeSegurancaMailable;
use App\Modules\Tenant\Models\Rede;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\{DB, Mail, Schema};
use LogicException;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

class CatalogoDeSegurancaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private function catalogo(): CatalogoDeSeguranca
    {
        return $this->app->make(CatalogoDeSeguranca::class);
    }

    private function ligar(Rede $rede, bool $obrigatoria, bool $exportar, bool $troca = false): void
    {
        $rede->forceFill(['exigir_2fa' => $obrigatoria, 'confirmacao_ligada' => $exportar, 'troca_senha_periodica' => $troca])->save();
    }

    public function test_catalogo_lista_os_cinco_itens_na_ordem(): void
    {
        $chaves = array_map(fn (ItemDeSeguranca $i) => $i->chave(), $this->catalogo()->itens());

        // O quinto (computador autorizado, ADR-0037) e opcional: peso 0, fora da nota.
        $this->assertSame(['senha_forte', 'dois_fatores_obrigatorio', 'dois_fatores_exportar', 'troca_senha_periodica', 'computador_autorizado'], $chaves);
        $this->assertNull($this->catalogo()->item('inexistente'));
        $this->assertSame('dois_fatores_exportar', $this->catalogo()->item('dois_fatores_exportar')?->chave());
    }

    public function test_pesos_do_catalogo_somam_100(): void
    {
        // A tela mostra "+N pts" com o peso cru, e a nota e normalizada: se nao somam 100, os dois divergem.
        $this->assertSame(100, array_sum(array_map(fn (ItemDeSeguranca $i): int => $i->peso(), $this->catalogo()->itens())));
    }

    /**
     * Pesos 20/50/20/10: a chegada da troca periodica nao derruba o nivel de nenhuma rede (2FA
     * obrigatoria continua em "Forte", exportar continua em "Boa"); so o 100 vira 90 ate ligar o item.
     */
    public function test_nota_e_nivel_nas_combinacoes(): void
    {
        $rede = $this->criarRede()['rede'];

        foreach ([
            [false, false, false, 20, NivelDeSeguranca::Basica, 'Básica'],
            [false, true, false, 40, NivelDeSeguranca::Boa, 'Boa'],
            [true, false, false, 70, NivelDeSeguranca::Forte, 'Forte'],
            [true, true, false, 90, NivelDeSeguranca::Forte, 'Forte'],
            [false, false, true, 30, NivelDeSeguranca::Basica, 'Básica'],
            [true, true, true, 100, NivelDeSeguranca::Excelente, 'Excelente'],
        ] as [$obrigatoria, $exportar, $troca, $nota, $nivel, $rotulo]) {
            $this->ligar($rede, $obrigatoria, $exportar, $troca);

            $this->assertSame($nota, $this->catalogo()->nota($rede));
            $this->assertSame($nivel, NivelDeSeguranca::daNota($nota));
            $this->assertSame($rotulo, $nivel->rotulo());
        }
    }

    public function test_limites_e_cores_dos_niveis(): void
    {
        $this->assertSame(NivelDeSeguranca::Basica, NivelDeSeguranca::daNota(39));
        $this->assertSame(NivelDeSeguranca::Boa, NivelDeSeguranca::daNota(40));
        $this->assertSame(NivelDeSeguranca::Boa, NivelDeSeguranca::daNota(69));
        $this->assertSame(NivelDeSeguranca::Forte, NivelDeSeguranca::daNota(70));
        $this->assertSame(NivelDeSeguranca::Forte, NivelDeSeguranca::daNota(99));
        $this->assertSame(NivelDeSeguranca::Excelente, NivelDeSeguranca::daNota(100));
        $this->assertSame('#b42318', NivelDeSeguranca::Basica->cor());
        $this->assertSame('#a15c07', NivelDeSeguranca::Boa->cor());
        $this->assertSame('#0f6b37', NivelDeSeguranca::Forte->cor());
        $this->assertSame('#0f6b37', NivelDeSeguranca::Excelente->cor());
    }

    public function test_item_novo_no_catalogo_mantem_a_escala(): void
    {
        $rede = $this->criarRede()['rede'];
        $this->ligar($rede, true, true);

        $fantasma = new class implements ItemDeSeguranca
        {
            public function chave(): string
            {
                return 'fantasma';
            }

            public function nome(): string
            {
                return 'Fantasma';
            }

            public function descricao(): string
            {
                return '';
            }

            public function icone(): string
            {
                return 'feather-x';
            }

            public function peso(): int
            {
                return 100;
            }

            public function sempreAtivo(): bool
            {
                return false;
            }

            public function oQueMuda(): array
            {
                return [];
            }

            public function semIsso(): string
            {
                return '';
            }

            public function comoFunciona(): string
            {
                return '';
            }

            public function ativo(Rede $rede): bool
            {
                return false;
            }

            public function definir(Rede $rede, bool $ativo): void {}
        };

        $catalogo = new CatalogoDeSeguranca([...$this->catalogo()->itens(), $fantasma]);

        // 90 de 200 (a troca periodica desligada).
        $this->assertSame(45, $catalogo->nota($rede));
    }

    public function test_faltam_vem_do_maior_peso_para_o_menor(): void
    {
        $rede = $this->criarRede()['rede'];
        $this->ligar($rede, false, false);

        $this->assertSame(
            ['dois_fatores_obrigatorio', 'dois_fatores_exportar', 'troca_senha_periodica'],
            array_map(fn (ItemDeSeguranca $i) => $i->chave(), $this->catalogo()->faltam($rede)),
        );

        $this->ligar($rede, true, false);
        $this->assertSame(
            ['dois_fatores_exportar', 'troca_senha_periodica'],
            array_map(fn (ItemDeSeguranca $i) => $i->chave(), $this->catalogo()->faltam($rede)),
        );

        $this->ligar($rede, true, true, true);
        $this->assertSame([], $this->catalogo()->faltam($rede));
    }

    public function test_senha_forte_nao_pode_ser_definida(): void
    {
        $rede = $this->criarRede()['rede'];
        $senha = $this->catalogo()->item('senha_forte');

        $this->assertTrue($senha->sempreAtivo());
        $this->assertTrue($senha->ativo($rede));

        $this->expectException(LogicException::class);
        $senha->definir($rede, false);
    }

    public function test_ligar_exigencia_para_exportar_grava_registra_e_avisa_os_outros_admins(): void
    {
        Mail::fake();
        $a = $this->criarRede('a');
        $outroAdmin = $this->criarUsuarioComum($a['rede'], $a['empresa'], PerfilAcesso::ADMIN);
        $this->actingAs($a['usuario']);

        $this->catalogo()->item('dois_fatores_exportar')->definir($a['rede'], true);

        $this->assertTrue($a['rede']->fresh()->confirmacao_ligada);

        $atividade = Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar->value)->first();
        $this->assertNotNull($atividade);
        $this->assertSame($a['usuario']->id, $atividade->causer_id);
        $this->assertSame($a['rede']->id, (int) $atividade->subject_id);

        // Os avisos saem por defer(): fora de uma requisicao, dispara-se a fila na mao.
        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $destinatarios = Mail::sent(AvisoDeSegurancaMailable::class, fn (AvisoDeSegurancaMailable $m) => $m->tipo === TipoAviso::ExigenciaDoisFatoresExportarAlterada)
            ->flatMap(fn ($m) => collect($m->to)->pluck('address'))->all();
        $this->assertSame([$outroAdmin->email], $destinatarios);

        $this->catalogo()->item('dois_fatores_exportar')->definir($a['rede'], false);

        $this->assertFalse($a['rede']->fresh()->confirmacao_ligada);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar->value)->count());
    }

    public function test_mesmo_valor_nao_registra(): void
    {
        Mail::fake();
        $a = $this->criarRedeAutenticada();

        $this->catalogo()->item('dois_fatores_exportar')->definir($a['rede'], false);

        $this->assertSame(0, Activity::query()->whereIn('description', [
            DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar->value,
            DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar->value,
        ])->count());
        Mail::assertNothingSent();
    }

    public function test_dois_fatores_obrigatorio_delega_ao_servico_da_rede(): void
    {
        Mail::fake();
        $a = $this->criarRedeAutenticada();

        $this->catalogo()->item('dois_fatores_obrigatorio')->definir($a['rede'], true);

        $this->assertTrue($a['rede']->fresh()->exigir_2fa);
        $this->assertSame(1, Activity::query()->where('description', DescricaoAtividade::RedePassouAExigirDoisFatores->value)->count());
    }

    public function test_ligar_na_rede_a_nao_mexe_na_rede_b(): void
    {
        Mail::fake();
        $b = $this->criarRede('b');
        $a = $this->criarRede('a');
        $this->actingAs($a['usuario']);

        $this->catalogo()->item('dois_fatores_exportar')->definir($a['rede'], true);

        $this->assertFalse($b['rede']->fresh()->confirmacao_ligada);
        $this->assertSame(20, $this->catalogo()->nota($b['rede']->fresh()));
        $this->assertSame(40, $this->catalogo()->nota($a['rede']->fresh()));
    }

    public function test_coluna_fora_do_fillable(): void
    {
        $rede = $this->criarRede()['rede'];

        $rede->fill(['confirmacao_ligada' => true])->save();

        $this->assertFalse($rede->fresh()->confirmacao_ligada);
    }

    public function test_migration_desce_e_sobe(): void
    {
        $migration = require base_path('app/Modules/Tenant/Migrations/2026_12_20_100001_add_exigir_2fa_exportar_to_redes_table.php');
        // A coluna foi renomeada pela Confirmacao de identidade (ADR-0038): o rollback desfaz essa antes.
        $confirmacao = require base_path('app/Modules/Tenant/Migrations/2026_12_23_100001_confirmacao_de_identidade_na_rede.php');

        $this->assertTrue(Schema::hasColumn('redes', 'confirmacao_ligada'));

        $confirmacao->down();
        $migration->down();

        try {
            $this->assertFalse(Schema::hasColumn('redes', 'exigir_2fa_exportar'));
        } finally {
            $migration->up();
            $confirmacao->up();
        }

        $this->assertTrue(Schema::hasColumn('redes', 'confirmacao_ligada'));
        $this->assertFalse((bool) DB::table('redes')->where('confirmacao_ligada', true)->exists());
    }
}
