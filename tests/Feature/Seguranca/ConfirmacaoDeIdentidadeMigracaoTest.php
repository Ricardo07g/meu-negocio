<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\Seguranca\Configuracoes\CatalogoDeSeguranca;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/** O "2FA para exportar" vira a "Confirmacao de identidade" sem mudar o que a rede tinha (ADR-0038). */
class ConfirmacaoDeIdentidadeMigracaoTest extends TestCase
{
    use CriaTenant, RefreshDatabase;

    private const MIGRATION = 'app/Modules/Tenant/Migrations/2026_12_23_100001_confirmacao_de_identidade_na_rede.php';

    /** Volta ao desenho antigo, deixa o teste preparar as redes nele e sobe de novo. */
    private function migrarDoDesenhoAntigo(callable $preparar): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->down();

        try {
            $preparar();
        } finally {
            $migration->up();
        }
    }

    public function test_rede_que_exigia_2fa_para_exportar_fica_ligada_so_com_exportacoes_e_so_codigo(): void
    {
        ['rede' => $rede] = $this->criarRede();

        $this->migrarDoDesenhoAntigo(fn () => DB::table('redes')->where('id', $rede->id)
            ->update(['exigir_2fa_exportar' => true, 'exigir_2fa_exportar_modo' => 'cada_download']));

        $linha = DB::table('redes')->find($rede->id);
        $this->assertTrue((bool) $linha->confirmacao_ligada);
        $this->assertSame('so_codigo', $linha->confirmacao_metodo);
        $this->assertSame(15, (int) $linha->confirmacao_minutos);
        $this->assertSame('cada_download', $linha->confirmacao_exportacao_modo);
        $this->assertTrue((bool) $linha->confirmacao_exportacoes);
        $this->assertFalse((bool) $linha->confirmacao_contas_admin);
        $this->assertFalse((bool) $linha->confirmacao_usuarios);
        $this->assertFalse((bool) $linha->confirmacao_perfis);
    }

    public function test_rede_sem_a_exigencia_fica_desligada_com_os_padroes(): void
    {
        ['rede' => $rede] = $this->criarRede();

        $this->migrarDoDesenhoAntigo(fn () => DB::table('redes')->where('id', $rede->id)->update(['exigir_2fa_exportar' => false]));

        $linha = DB::table('redes')->find($rede->id);
        $this->assertFalse((bool) $linha->confirmacao_ligada);
        $this->assertSame('senha_ou_codigo', $linha->confirmacao_metodo);
        $this->assertSame(15, (int) $linha->confirmacao_minutos);
        $this->assertSame('janela', $linha->confirmacao_exportacao_modo);
        $this->assertTrue((bool) $linha->confirmacao_exportacoes);
        $this->assertTrue((bool) $linha->confirmacao_contas_admin);
        $this->assertFalse((bool) $linha->confirmacao_usuarios);
        $this->assertFalse((bool) $linha->confirmacao_perfis);
    }

    public function test_rede_desligada_que_guardava_um_codigo_a_cada_arquivo_volta_para_a_janela(): void
    {
        ['rede' => $rede] = $this->criarRede();

        // O item antigo guardava o modo ao desligar: "a cada download" com a exigencia desligada.
        $this->migrarDoDesenhoAntigo(fn () => DB::table('redes')->where('id', $rede->id)
            ->update(['exigir_2fa_exportar' => false, 'exigir_2fa_exportar_modo' => 'cada_download']));

        // Com "senha ou codigo" (o padrao do item desligado) esse modo nao existe: ninguem o liga
        // sem escolher de novo.
        $linha = DB::table('redes')->find($rede->id);
        $this->assertFalse((bool) $linha->confirmacao_ligada);
        $this->assertSame('senha_ou_codigo', $linha->confirmacao_metodo);
        $this->assertSame('janela', $linha->confirmacao_exportacao_modo);
    }

    public function test_item_fica_ativo_exatamente_onde_o_2fa_para_exportar_estava(): void
    {
        ['rede' => $com] = $this->criarRede('a');
        ['rede' => $sem] = $this->criarRede('b');
        $catalogo = app(CatalogoDeSeguranca::class);
        $notaSemAntes = $catalogo->nota($sem);

        $this->migrarDoDesenhoAntigo(fn () => DB::table('redes')->where('id', $com->id)->update(['exigir_2fa_exportar' => true]));

        // Mesmo peso, mesmo "ativo": a nota nao muda no deploy.
        $this->assertTrue($catalogo->item('dois_fatores_exportar')->ativo($com->refresh()));
        $this->assertFalse($catalogo->item('dois_fatores_exportar')->ativo($sem->refresh()));
        $this->assertSame($notaSemAntes, $catalogo->nota($sem));
        $this->assertSame($notaSemAntes + 20, $catalogo->nota($com));
    }

    public function test_down_volta_as_colunas_antigas(): void
    {
        ['rede' => $rede] = $this->criarRede();
        $rede->forceFill(['confirmacao_ligada' => true, 'confirmacao_exportacao_modo' => 'cada_download'])->save();
        $migration = require base_path(self::MIGRATION);

        $migration->down();

        try {
            $this->assertFalse(Schema::hasColumn('redes', 'confirmacao_metodo'));
            $linha = DB::table('redes')->find($rede->id);
            $this->assertTrue((bool) $linha->exigir_2fa_exportar);
            $this->assertSame('cada_download', $linha->exigir_2fa_exportar_modo);
        } finally {
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumns('redes', ['confirmacao_ligada', 'confirmacao_metodo', 'confirmacao_minutos', 'confirmacao_usuarios']));
    }
}
