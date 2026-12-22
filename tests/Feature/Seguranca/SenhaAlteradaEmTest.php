<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Password, Schema};
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DoisFatores;
use Tests\TestCase;

/**
 * `usuarios.senha_alterada_em` (spec troca de senha, 8.1): o proprio model grava quando a senha
 * muda, em qualquer caminho — e a troca e a referencia do prazo e do pedido do Admin.
 */
class SenhaAlteradaEmTest extends TestCase
{
    use DoisFatores;
    use RefreshDatabase;

    private const FORTE = 'senhaForte2026';

    public function test_criar_usuario_grava_senha_alterada_em(): void
    {
        $this->travelTo(now()->startOfSecond());
        $contexto = $this->criarRede();

        $this->assertTrue($contexto['usuario']->refresh()->senha_alterada_em?->equalTo(now()));
    }

    public function test_ligar_o_2fa_nao_marca_troca_de_senha(): void
    {
        ['usuario' => $usuario] = $this->criarRedeAutenticada();
        $antes = now()->subDays(200)->startOfSecond();
        $usuario->newQuery()->whereKey($usuario->getKey())->update(['senha_alterada_em' => $antes]);

        // Ligar o 2FA derruba as outras sessoes (logoutOtherDevices), que regrava o hash da MESMA senha.
        $this->post(route('perfil.dois-fatores.iniciar'))->assertRedirect();
        $this->post(route('perfil.dois-fatores.confirmar'), ['codigo' => $this->codigoAtual($usuario), 'senha_2fa' => 'password'])
            ->assertSessionHas('sucesso');

        $this->assertTrue($usuario->refresh()->temDoisFatoresAtivo());
        $this->assertEquals($antes, $usuario->senha_alterada_em);
    }

    public function test_rehash_no_login_nao_marca_troca_de_senha(): void
    {
        ['usuario' => $usuario] = $this->criarRede();
        // Hash com custo diferente do configurado: o login refaz o hash da mesma senha.
        $hashAntigo = Hash::make('password', ['rounds' => ((int) config('hashing.bcrypt.rounds')) + 1]);
        $antes = now()->subDays(200)->startOfSecond();
        $usuario->newQuery()->whereKey($usuario->getKey())->update(['password' => $hashAntigo, 'senha_alterada_em' => $antes]);

        $this->post(route('login'), ['email' => $usuario->email, 'password' => 'password'])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertNotSame($hashAntigo, $usuario->refresh()->password, 'o login deveria ter refeito o hash');
        $this->assertEquals($antes, $usuario->senha_alterada_em);
    }

    public function test_trocar_senha_no_perfil_grava(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $this->travel(3)->days();

        $this->post(route('perfil.senha'), [
            'senha_atual' => 'password',
            'password' => self::FORTE,
            'password_confirmation' => self::FORTE,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($contexto['usuario']->refresh()->senha_alterada_em?->isSameMinute(now()));
    }

    public function test_redefinir_por_email_grava(): void
    {
        $contexto = $this->criarRede();
        $this->travel(3)->days();
        $token = Password::createToken($contexto['usuario']);

        $this->post(route('senha.redefinir'), [
            'token' => $token,
            'email' => $contexto['usuario']->email,
            'password' => self::FORTE,
            'password_confirmation' => self::FORTE,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($contexto['usuario']->refresh()->senha_alterada_em?->isSameMinute(now()));
    }

    public function test_admin_editar_senha_grava(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa'], 'Recepcao');
        $this->travel(3)->days();

        $this->put(route('usuarios.update', $funcionario), [
            'nome' => $funcionario->nome,
            'email' => $funcionario->email,
            'password' => self::FORTE,
            'papel' => 'Recepcao',
            'empresas' => [$contexto['empresa']->id],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($funcionario->refresh()->senha_alterada_em?->isSameMinute(now()));
    }

    public function test_salvar_outro_campo_nao_mexe(): void
    {
        $usuario = $this->criarRede()['usuario']->refresh();
        $antes = $usuario->senha_alterada_em;
        $this->travel(3)->days();

        $usuario->update(['nome' => 'Outro nome']);

        $this->assertTrue($usuario->refresh()->senha_alterada_em?->equalTo($antes));
    }

    public function test_coluna_fora_da_trilha(): void
    {
        $usuario = $this->criarRede()['usuario'];
        $usuario->forceFill(['password' => Hash::make(self::FORTE)])->save();

        $comAColuna = Activity::query()->get()->filter(
            fn (Activity $a): bool => str_contains((string) json_encode($a->properties), 'senha_alterada_em'),
        );

        $this->assertCount(0, $comAColuna);
    }

    public function test_migrations_sao_reversiveis(): void
    {
        $colunasDaRede = ['troca_senha_periodica', 'troca_senha_dias', 'troca_senha_desde', 'troca_senha_pedida_em', 'troca_senha_vale_a_partir'];

        /** @var Migration $usuarios */
        $usuarios = require base_path('app/Modules/Usuario/Migrations/2026_12_21_100001_add_senha_alterada_em_to_usuarios_table.php');
        /** @var Migration $redes */
        $redes = require base_path('app/Modules/Tenant/Migrations/2026_12_21_100002_add_troca_de_senha_to_redes_table.php');

        $redes->down();
        $usuarios->down();
        $this->assertFalse(Schema::hasColumn('usuarios', 'senha_alterada_em'));
        foreach ($colunasDaRede as $coluna) {
            $this->assertFalse(Schema::hasColumn('redes', $coluna), $coluna);
        }

        $usuarios->up();
        $redes->up();
        $this->assertTrue(Schema::hasColumn('usuarios', 'senha_alterada_em'));
        foreach ($colunasDaRede as $coluna) {
            $this->assertTrue(Schema::hasColumn('redes', $coluna), $coluna);
        }
    }

    public function test_rede_nova_nasce_sem_troca_e_com_45_dias(): void
    {
        $rede = $this->criarRede()['rede'];

        // Na instancia nova (antes de reler o banco) o periodo ja e o padrao.
        $this->assertSame(45, $rede->troca_senha_dias);

        $rede->refresh();
        $this->assertFalse($rede->troca_senha_periodica);
        $this->assertSame(45, $rede->troca_senha_dias);
        $this->assertNull($rede->troca_senha_pedida_em);
    }
}
