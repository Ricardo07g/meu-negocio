<?php

declare(strict_types=1);

namespace Tests\Feature\Seguranca;

use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ParteDaConfirmacao, ResultadoConfirmacao};
use App\Modules\Seguranca\Services\{ConfirmacaoDeIdentidade, PoliticaDeConfirmacao};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\{ArraySessionHandler, Store};
use Tests\Concerns\{CriaTenant, DoisFatores, LigaConfirmacao};
use Tests\TestCase;

/** A politica da rede sobre onde e como pedir "Confirme que e voce" (ADR-0038). */
class PoliticaDeConfirmacaoTest extends TestCase
{
    use CriaTenant, DoisFatores, LigaConfirmacao, RefreshDatabase;

    private function politica(): PoliticaDeConfirmacao
    {
        return app(PoliticaDeConfirmacao::class);
    }

    /** Requisicao com a rota casada e o alvo ja resolvido, como chega ao middleware. */
    private function requisicao(Usuario $autor, string $metodo, string $url, array $dados = [], ?Usuario $alvo = null): Request
    {
        $request = Request::create($url, $metodo, $dados);
        $rota = app('router')->getRoutes()->match($request);
        $rota->bind($request);
        if ($alvo !== null) {
            $rota->setParameter('usuario', $alvo);
        }
        $request->setRouteResolver(fn () => $rota);
        $request->setUserResolver(fn () => $autor);

        return $request;
    }

    private function comSessao(Usuario $usuario): Request
    {
        $request = Request::create('/');
        // Uma sessao por requisicao (o driver do app e um so objeto compartilhado).
        $sessao = new Store('teste', new ArraySessionHandler(120));
        $sessao->start();
        $request->setLaravelSession($sessao);
        $request->setUserResolver(fn () => $usuario);

        return $request;
    }

    public function test_desligada_nao_exige_nenhuma_parte(): void
    {
        ['rede' => $rede] = $this->criarRede();

        $this->assertFalse($this->politica()->ligada($rede));
        foreach (ParteDaConfirmacao::cases() as $parte) {
            $this->assertFalse($this->politica()->exige($rede, $parte), $parte->value);
        }
    }

    public function test_ligada_exige_so_as_partes_marcadas(): void
    {
        ['rede' => $rede] = $this->criarRede();
        $this->ligarConfirmacao($rede, [ParteDaConfirmacao::GestaoDeUsuarios]);

        $this->assertTrue($this->politica()->exige($rede, ParteDaConfirmacao::GestaoDeUsuarios));
        $this->assertFalse($this->politica()->exige($rede, ParteDaConfirmacao::Exportacoes));
        $this->assertTrue($this->politica()->exige($rede, ParteDaConfirmacao::Exportacoes, ParteDaConfirmacao::GestaoDeUsuarios));
    }

    public function test_metodo_e_minutos_da_rede_desligada_sao_os_padroes(): void
    {
        ['rede' => $rede] = $this->criarRede();
        $rede->forceFill(['confirmacao_metodo' => MetodoDeConfirmacao::SoCodigo->value, 'confirmacao_minutos' => 60])->save();

        $this->assertSame(MetodoDeConfirmacao::SenhaOuCodigo, $this->politica()->metodo($rede));
        $this->assertSame(15, $this->politica()->minutosDoCodigo($rede));

        $this->ligarConfirmacao($rede, metodo: MetodoDeConfirmacao::SoCodigo, minutos: 60);

        $this->assertSame(MetodoDeConfirmacao::SoCodigo, $this->politica()->metodo($rede->refresh()));
        $this->assertSame(60, $this->politica()->minutosDoCodigo($rede));
    }

    public function test_editar_admin_e_parte_contas_de_admin(): void
    {
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $outroAdmin = $this->criarUsuarioComum($rede, $empresa, PerfilAcesso::ADMIN);

        $partes = $this->politica()->partesDaAcao(
            $this->requisicao($admin, 'PUT', '/usuarios/'.$outroAdmin->id, ['nome' => 'X'], $outroAdmin),
            ParteDaConfirmacao::GestaoDeUsuarios,
        );

        $this->assertSame([ParteDaConfirmacao::ContasDeAdmin], $partes);
    }

    public function test_dar_o_perfil_admin_soma_contas_de_admin(): void
    {
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $comum = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');

        $promover = $this->politica()->partesDaAcao(
            $this->requisicao($admin, 'PUT', '/usuarios/'.$comum->id, ['papel' => 'Admin'], $comum),
            ParteDaConfirmacao::GestaoDeUsuarios,
        );
        $manter = $this->politica()->partesDaAcao(
            $this->requisicao($admin, 'PUT', '/usuarios/'.$comum->id, ['papel' => 'Recepcao'], $comum),
            ParteDaConfirmacao::GestaoDeUsuarios,
        );
        $criarAdmin = $this->politica()->partesDaAcao(
            $this->requisicao($admin, 'POST', '/usuarios', ['papel' => 'admin']),
            ParteDaConfirmacao::GestaoDeUsuarios,
        );

        $this->assertSame([ParteDaConfirmacao::GestaoDeUsuarios, ParteDaConfirmacao::ContasDeAdmin], $promover);
        $this->assertSame([ParteDaConfirmacao::GestaoDeUsuarios], $manter);
        $this->assertSame([ParteDaConfirmacao::GestaoDeUsuarios, ParteDaConfirmacao::ContasDeAdmin], $criarAdmin);
    }

    public function test_parte_que_nao_e_de_usuarios_volta_sozinha(): void
    {
        ['usuario' => $admin] = $this->criarRede();

        $this->assertSame(
            [ParteDaConfirmacao::PerfisDeAcesso],
            $this->politica()->partesDaAcao($this->requisicao($admin, 'POST', '/perfis-acesso', ['papel' => 'Admin']), ParteDaConfirmacao::PerfisDeAcesso),
        );
    }

    public function test_senha_vale_5_minutos_e_codigo_a_validade_da_rede(): void
    {
        ['rede' => $rede, 'empresa' => $empresa, 'usuario' => $admin] = $this->criarRede();
        $this->ligarConfirmacao($rede, minutos: 30);
        $semDoisFatores = $this->criarUsuarioComum($rede, $empresa, 'Recepcao');
        $this->ativarDoisFatores($admin);
        $confirmacao = app(ConfirmacaoDeIdentidade::class);

        $porSenha = $this->comSessao($semDoisFatores);
        $this->assertSame(ResultadoConfirmacao::Confirmada, $confirmacao->tentar($porSenha, $semDoisFatores, 'password'));
        $porCodigo = $this->comSessao($admin);
        $this->assertSame(ResultadoConfirmacao::Confirmada, $confirmacao->tentar($porCodigo, $admin, $this->codigoAtual($admin)));

        $this->travel(4)->minutes();
        $this->assertTrue($confirmacao->valida($porSenha));
        $this->travel(2)->minutes();
        $this->assertFalse($confirmacao->valida($porSenha), 'senha: 5 minutos');
        $this->assertTrue($confirmacao->valida($porCodigo));

        $this->travel(23)->minutes();
        $this->assertTrue($confirmacao->valida($porCodigo), 'codigo: 29 minutos de 30');
        $this->travel(2)->minutes();
        $this->assertFalse($confirmacao->valida($porCodigo), 'codigo: 31 minutos de 30');
    }

    public function test_isolamento_a_validade_e_da_rede_de_quem_confirmou(): void
    {
        ['rede' => $redeA, 'usuario' => $adminA] = $this->criarRede('a');
        ['usuario' => $adminB] = $this->criarRede('b');
        $this->ligarConfirmacao($redeA, minutos: 60);
        $this->ativarDoisFatores($adminA);
        $this->ativarDoisFatores($adminB);
        $confirmacao = app(ConfirmacaoDeIdentidade::class);

        $a = $this->comSessao($adminA);
        $confirmacao->tentar($a, $adminA, $this->codigoAtual($adminA));
        $b = $this->comSessao($adminB);
        $confirmacao->tentar($b, $adminB, $this->codigoAtual($adminB));

        $this->travel(20)->minutes();

        $this->assertTrue($confirmacao->valida($a), 'rede A: 60 minutos');
        $this->assertFalse($confirmacao->valida($b), 'rede B (desligada): 15 minutos');
    }
}
