<?php

declare(strict_types=1);

namespace Tests\Feature\Venda;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Seguranca\Services\ComputadorAutorizado;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Venda\Models\AprovacaoDeDesconto;
use Carbon\CarbonImmutable;
use Database\Factories\{AprovacaoDeDescontoFactory, AutorizacaoDeComputadorFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\PedeDesconto;
use Tests\TestCase;

/**
 * O sino reune o que espera a pessoa (spec 2026-12-22, secao 11): computadores (so o Admin) e os
 * descontos que ela pode aprovar. Ele so leva ao pedido: nunca aprova.
 */
class SinoDeDescontoTest extends TestCase
{
    use PedeDesconto;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-23 15:00:00', 'UTC'));
        $this->montarLoja();
        $this->vendedor->forceFill(['nome' => 'Joana'])->saveQuietly();
    }

    private function pedidoDe(Usuario $pessoa, float $tabela = 230, float $cobrado = 210): AprovacaoDeDesconto
    {
        return AprovacaoDeDescontoFactory::new()->valores($tabela, $cobrado)->create(['solicitante_id' => $pessoa->id]);
    }

    private function outroVendedor(): Usuario
    {
        return $this->criarUsuarioComum($this->loja['rede'], $this->loja['empresa'], 'Vendedor');
    }

    /** So o sino: a mesma pagina tem outros links. */
    private function sinoDe(Usuario $pessoa): TestResponse
    {
        $this->entrarComo($pessoa);
        $pagina = (string) $this->get(route('dashboard'))->assertOk()->getContent();
        preg_match('#<!-- sino -->.*?<!-- /sino -->#s', $pagina, $sino);

        return TestResponse::fromBaseResponse(response($sino[0] ?? ''));
    }

    public function test_gerente_ve_o_pedido_e_o_caminho_mas_nao_aprova_pelo_sino(): void
    {
        $pedido = $this->pedidoDe($this->vendedor);
        $this->travel(2)->minutes();

        $sino = $this->sinoDe($this->gerente)
            ->assertSee('data-total="1"', false)
            ->assertSee('Joana')
            ->assertSee('pede 8,7% de desconto')
            ->assertSee('Maria Souza · R$ 210,00 · há 2 min')
            ->assertSee(route('aprovacoes-desconto.show', $pedido->id), false)
            ->assertDontSee(route('aprovacoes-desconto.aprovar', $pedido->id), false)
            ->assertDontSee('data-sino-computadores', false);

        $this->assertStringNotContainsString('<form', (string) $sino->getContent());
    }

    public function test_so_entra_o_que_a_pessoa_pode_aprovar(): void
    {
        $filial = $this->criarEmpresaExtra($this->loja['rede']->id, 'Filial');
        $cabe = $this->pedidoDe($this->vendedor);
        $this->pedidoDe($this->outroVendedor(), 100, 50);
        $this->pedidoDe($this->criarUsuarioComum($this->loja['rede'], $filial, 'Vendedor'));
        $this->pedidoDe($this->gerente);
        $this->entrarComo($this->gerente);

        $resposta = $this->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 1, 'computadores' => null]);
        $this->assertStringContainsString(route('aprovacoes-desconto.show', $cabe->id), (string) $resposta->json('descontos_html'));

        $this->entrarComo($this->loja['usuario']);
        $this->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 4]);
    }

    /** 10% com teto de 10%: cabe para aprovar, entao tem de aparecer na lista e no sino. */
    public function test_desconto_igual_ao_teto_aparece_na_lista_e_no_sino(): void
    {
        $pedido = $this->pedidoDe($this->vendedor, 100, 90);
        $this->entrarComo($this->gerente);

        $this->get(route('aprovacoes-desconto.index'))->assertViewHas('pendentes', fn ($p) => $p->pluck('id')->all() === [$pedido->id]);
        $this->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 1]);
    }

    public function test_mostra_os_cinco_que_vencem_antes_e_conta_todos(): void
    {
        $pedidos = collect(range(1, 6))->map(function (int $i): AprovacaoDeDesconto {
            $pedido = $this->pedidoDe($this->outroVendedor());
            $pedido->forceFill(['expira_em' => now()->addMinutes(15 - $i)])->save();

            return $pedido;
        });
        $this->entrarComo($this->gerente);

        $html = (string) $this->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 6])->json('descontos_html');

        preg_match_all('#aprovacoes-desconto/(\d+)"#', $html, $ids);
        $this->assertSame($pedidos->reverse()->take(5)->pluck('id')->map(fn ($id) => (string) $id)->values()->all(), $ids[1]);
    }

    /** No Meu Perfil o sino e o contador do menu dizem o mesmo que nas outras telas. */
    public function test_meu_perfil_mostra_os_pedidos_de_quem_aprova(): void
    {
        $this->pedidoDe($this->vendedor);
        $this->entrarComo($this->gerente);

        $this->get(route('perfil.index'))->assertOk()->assertSee('data-total="1"', false)->assertSee('data-contador-menu', false);
    }

    /** Preso na configuracao do 2FA que a rede exige, ninguem ve pedido: nem no sino, nem no menu. */
    public function test_quem_ainda_nao_configurou_o_2fa_exigido_nao_ve_pedidos(): void
    {
        $this->pedidoDe($this->vendedor);
        $this->loja['rede']->forceFill(['exigir_2fa' => true])->save();

        foreach ([$this->gerente, $this->loja['usuario']] as $pessoa) {
            $this->entrarComo($pessoa);
            $this->get(route('perfil.index'))->assertOk()
                ->assertDontSee('data-sino', false)->assertDontSee('data-contador-menu', false)->assertDontSee('Joana');
            $this->getJson(route('sino.pendencias'))->assertForbidden();
        }
    }

    /** O item ligou em outra aba depois desta pagina: ela conta o pedido e oferece atualizar. */
    public function test_admin_tem_sempre_onde_ver_o_aviso_de_computador_novo(): void
    {
        $this->sinoDe($this->loja['usuario'])->assertSee('data-sino-computadores', false)->assertSee('data-sino-novos', false)->assertDontSee('Nenhum computador esperando.');
        $this->sinoDe($this->gerente)->assertDontSee('data-sino-computadores', false);
    }

    public function test_admin_ve_os_dois_grupos_somados(): void
    {
        $this->loja['rede']->forceFill(['computador_autorizado' => true])->save();
        AutorizacaoDeComputadorFactory::new()->create(['usuario_id' => $this->vendedor->id]);
        $token = Str::random(40);
        AutorizacaoDeComputadorFactory::new()->aprovada()->doToken($token)->create(['usuario_id' => $this->loja['usuario']->id]);
        $this->pedidoDe($this->vendedor);
        $this->entrarComo($this->loja['usuario']);

        $this->withCookie(ComputadorAutorizado::COOKIE, $token)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-sino-computadores', false)
            ->assertSee('data-sino-descontos', false)
            ->assertSee('data-total="2"', false);
        $this->withCookie(ComputadorAutorizado::COOKIE, $token)->withCredentials()->getJson(route('sino.pendencias'))
            ->assertOk()->assertJson(['total' => 2, 'computadores' => 1]);
    }

    public function test_quem_nao_aprova_nao_tem_sino(): void
    {
        $this->pedidoDe($this->outroVendedor());

        $this->assertSame('', $this->sinoDe($this->vendedor)->getContent());
        $this->getJson(route('sino.pendencias'))->assertForbidden();
        $this->assertSame(0, Atividade::withoutGlobalScopes()->where('description', DescricaoAtividade::AcaoNegada->value)->count(), 'A consulta de fundo nao e tentativa de acesso.');
    }

    public function test_pedido_vencido_sai_do_sino(): void
    {
        $this->pedidoDe($this->vendedor);
        $this->travel(15)->minutes();
        $this->entrarComo($this->gerente);

        $this->getJson(route('sino.pendencias'))->assertOk()->assertJson(['total' => 0])->assertJsonPath('descontos_html', fn (string $html) => str_contains($html, 'Nenhum desconto esperando você.'));
    }

    /** Nome de cliente com HTML vira texto: a tela injeta este trecho com innerHTML. */
    public function test_html_no_nome_sai_escapado(): void
    {
        $nome = '<img src=x onerror=alert(1)>';
        $this->vendedor->forceFill(['nome' => $nome])->saveQuietly();
        $pedido = $this->pedidoDe($this->vendedor);
        $pedido->forceFill(['foto' => ['nome_cliente' => $nome] + $pedido->foto])->save();
        $this->entrarComo($this->gerente);

        $html = (string) $this->getJson(route('sino.pendencias'))->assertOk()->json('descontos_html');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertSame(2, substr_count($html, '&lt;img'), 'O vendedor e o cliente.');
    }

    /** A barreira do computador libera `identidade.*`: o layout de la nao pode contar os pedidos (ADR-0037). */
    public function test_navegador_nao_autorizado_e_telas_de_identidade_nao_mostram_pedidos(): void
    {
        config(['seguranca.confirmacao_identidade.modo' => 'ativo']);
        $this->pedidoDe($this->vendedor);
        $this->entrarComo($this->gerente);
        $this->get(route('identidade.confirmar'))->assertOk()->assertDontSee('data-sino', false)->assertDontSee('Joana');

        $this->loja['rede']->forceFill(['computador_autorizado' => true])->save();
        $this->entrarComo($this->gerente);
        $this->get(route('identidade.confirmar'))->assertOk()
            ->assertDontSee('data-sino', false)->assertDontSee('data-contador-menu', false)->assertDontSee('Joana');
        $this->assertNotSame(200, $this->getJson(route('sino.pendencias'))->status());
    }
}
