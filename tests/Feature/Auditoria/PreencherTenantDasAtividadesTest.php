<?php

declare(strict_types=1);

namespace Tests\Feature\Auditoria;

use App\Modules\Auditoria\Support\PreencherTenantDasAtividades;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Conta\Models\Conta;
use App\Modules\Tenant\Models\{Empresa, Plano, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\ClienteFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Backfill do tenant nas linhas da activity_log gravadas antes da trilha por rede.
 * Linhas inseridas cruas (DB::table), como estavam no banco antes da migracao.
 */
class PreencherTenantDasAtividadesTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    private function contaDa(Empresa $empresa): Conta
    {
        return Conta::withoutGlobalScopes()->where('empresa_id', $empresa->id)->firstOrFail();
    }

    private function linhaAntiga(array $campos): int
    {
        return DB::table('activity_log')->insertGetId(array_merge([
            'log_name' => 'default',
            'description' => 'linha antiga',
            'properties' => '[]',
            'created_at' => now()->subMonth(),
            'updated_at' => now()->subMonth(),
        ], $campos));
    }

    private function tenantDa(int $id): array
    {
        $linha = DB::table('activity_log')->where('id', $id)->first(['rede_id', 'empresa_id']);

        return [
            $linha->rede_id === null ? null : (int) $linha->rede_id,
            $linha->empresa_id === null ? null : (int) $linha->empresa_id,
        ];
    }

    public function test_preenche_a_rede_de_linha_antiga_pelo_causer_e_pelo_registro_afetado(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');
        $usuario = (new Usuario)->getMorphClass();
        $removido = $this->criarUsuarioComum($a['rede'], $a['empresa']);
        $removido->delete();
        $cliente = ClienteFactory::new()->create(['rede_id' => $a['rede']->id]);
        $contaB = $this->contaDa($b['empresa']);

        $peloCauser = $this->linhaAntiga(['causer_type' => $usuario, 'causer_id' => $a['usuario']->id]);
        $peloCauserRemovido = $this->linhaAntiga(['causer_type' => $usuario, 'causer_id' => $removido->id]);
        $pelaConta = $this->linhaAntiga(['subject_type' => (new Conta)->getMorphClass(), 'subject_id' => $contaB->id]);
        $peloCliente = $this->linhaAntiga(['subject_type' => (new Cliente)->getMorphClass(), 'subject_id' => $cliente->id]);
        $pelaRede = $this->linhaAntiga(['subject_type' => (new Rede)->getMorphClass(), 'subject_id' => $b['rede']->id]);
        $pelaEmpresa = $this->linhaAntiga(['subject_type' => (new Empresa)->getMorphClass(), 'subject_id' => $a['empresa']->id]);

        (new PreencherTenantDasAtividades)();

        $this->assertSame([$a['rede']->id, null], $this->tenantDa($peloCauser));
        $this->assertSame([$a['rede']->id, null], $this->tenantDa($peloCauserRemovido));
        $this->assertSame([$b['rede']->id, $b['empresa']->id], $this->tenantDa($pelaConta));
        $this->assertSame([$a['rede']->id, null], $this->tenantDa($peloCliente));
        $this->assertSame([$b['rede']->id, null], $this->tenantDa($pelaRede));
        $this->assertSame([$a['rede']->id, $a['empresa']->id], $this->tenantDa($pelaEmpresa));
    }

    public function test_ignora_o_que_nao_resolve_e_nao_mexe_no_que_ja_tem_rede(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $fantasma = $this->linhaAntiga(['subject_type' => 'App\\Modules\\Fantasma\\Models\\Fantasma', 'subject_id' => 1]);
        $semRede = $this->linhaAntiga(['subject_type' => (new Plano)->getMorphClass(), 'subject_id' => Plano::query()->value('id')]);
        $sujeitoApagado = $this->linhaAntiga(['subject_type' => (new Conta)->getMorphClass(), 'subject_id' => 999_999]);
        $jaPreenchida = $this->linhaAntiga([
            'rede_id' => $a['rede']->id,
            'causer_type' => (new Usuario)->getMorphClass(),
            'causer_id' => $b['usuario']->id,
        ]);
        // Rede pelo causer (A) quando o registro afetado nao diz a rede (sem a coluna): a
        // empresa de B nao entra numa linha de A.
        $semRedeNoRegistro = $this->linhaAntiga([
            'causer_type' => (new Usuario)->getMorphClass(),
            'causer_id' => $a['usuario']->id,
            'subject_type' => (new Plano)->getMorphClass(),
            'subject_id' => Plano::query()->value('id'),
        ]);

        (new PreencherTenantDasAtividades)();

        $this->assertSame([null, null], $this->tenantDa($fantasma));
        $this->assertSame([null, null], $this->tenantDa($semRede));
        $this->assertSame([null, null], $this->tenantDa($sujeitoApagado));
        $this->assertSame([$a['rede']->id, null], $this->tenantDa($jaPreenchida));
        $this->assertSame([$a['rede']->id, null], $this->tenantDa($semRedeNoRegistro));
    }

    /**
     * Como no `creating` da trilha: a linha e da rede do registro afetado, mesmo que quem fez
     * seja de outra rede — o diff e do registro, e quem fez nao leva a linha para a rede dele.
     */
    public function test_o_registro_afetado_vence_quem_fez(): void
    {
        $a = $this->criarRede('a');
        $b = $this->criarRede('b');

        $linha = $this->linhaAntiga([
            'causer_type' => (new Usuario)->getMorphClass(),
            'causer_id' => $a['usuario']->id,
            'subject_type' => (new Conta)->getMorphClass(),
            'subject_id' => $this->contaDa($b['empresa'])->id,
        ]);

        (new PreencherTenantDasAtividades)();

        $this->assertSame([$b['rede']->id, $b['empresa']->id], $this->tenantDa($linha));
    }

    /** Usuario e de nivel de rede: `usuarios.empresa_id` e so a preferencia de login. */
    public function test_usuario_como_registro_afetado_nao_ganha_unidade(): void
    {
        $a = $this->criarRede('a');
        $this->assertNotNull($a['usuario']->empresa_id);

        $linha = $this->linhaAntiga(['subject_type' => (new Usuario)->getMorphClass(), 'subject_id' => $a['usuario']->id]);

        (new PreencherTenantDasAtividades)();

        $this->assertSame([$a['rede']->id, null], $this->tenantDa($linha));
    }

    /**
     * Linha antiga sem categoria (log `default`) ganha a da trilha: criar/alterar/excluir e a
     * reabertura do caixa vao para `alteracoes`; acessos e 2FA, para `acessos`. O resto fica.
     */
    public function test_linha_antiga_do_log_default_ganha_a_categoria(): void
    {
        $this->criarRede('a');

        $linhas = [
            'alteracoes' => [
                $this->linhaAntiga(['description' => 'created', 'event' => 'created']),
                $this->linhaAntiga(['description' => 'updated', 'event' => 'updated']),
                $this->linhaAntiga(['description' => 'deleted', 'event' => 'deleted']),
                $this->linhaAntiga(['description' => 'Caixa reaberto']),
            ],
            'acessos' => [
                $this->linhaAntiga(['description' => 'Verificação em duas etapas ativada']),
                $this->linhaAntiga(['description' => 'Verificação em duas etapas desativada']),
                $this->linhaAntiga(['description' => 'Verificação em duas etapas redefinida pelo administrador']),
                $this->linhaAntiga(['description' => 'Verificação em duas etapas redefinida pelo suporte']),
                $this->linhaAntiga(['description' => 'Código de recuperação usado no login']),
                $this->linhaAntiga(['description' => 'Códigos de recuperação regenerados']),
                $this->linhaAntiga(['description' => 'Rede passou a exigir verificação em duas etapas']),
                $this->linhaAntiga(['description' => 'Rede deixou de exigir verificação em duas etapas']),
            ],
            'default' => [$this->linhaAntiga(['description' => 'algo que a trilha nao conhece'])],
            'exportacoes' => [$this->linhaAntiga(['log_name' => 'exportacoes', 'description' => 'created', 'event' => 'created'])],
        ];

        (new PreencherTenantDasAtividades)();

        foreach ($linhas as $categoria => $ids) {
            foreach ($ids as $id) {
                $linha = DB::table('activity_log')->where('id', $id)->first(['log_name', 'description']);
                $this->assertSame($categoria, $linha->log_name, $linha->description);
            }
        }
    }

    public function test_rodado_de_novo_nao_muda_nada(): void
    {
        $a = $this->criarRede('a');
        $this->linhaAntiga(['causer_type' => (new Usuario)->getMorphClass(), 'causer_id' => $a['usuario']->id]);
        $this->linhaAntiga(['subject_type' => (new Conta)->getMorphClass(), 'subject_id' => $this->contaDa($a['empresa'])->id]);
        $this->linhaAntiga(['subject_type' => 'App\\Modules\\Fantasma\\Models\\Fantasma', 'subject_id' => 1]);
        $this->linhaAntiga(['subject_type' => (new Usuario)->getMorphClass(), 'subject_id' => $a['usuario']->id, 'description' => 'updated', 'event' => 'updated']);
        $this->linhaAntiga(['description' => 'Verificação em duas etapas ativada']);

        (new PreencherTenantDasAtividades)();
        $depoisDaPrimeira = DB::table('activity_log')->orderBy('id')->get()->toArray();

        (new PreencherTenantDasAtividades)();

        $this->assertEquals($depoisDaPrimeira, DB::table('activity_log')->orderBy('id')->get()->toArray());
    }
}
