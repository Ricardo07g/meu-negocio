<?php

declare(strict_types=1);

namespace Tests\Feature\MultiTenant;

use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Arquivo\Models\Arquivo;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Produto\Models\Produto;
use App\Modules\Tenant\Models\{Empresa, Rede};
use App\Modules\Usuario\Models\Usuario;
use Database\Factories\{AgendamentoFactory, ClienteFactory, PagamentoFactory, ParcelaPagamentoFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Route};
use Tests\Concerns\CriaTenant;
use Tests\TestCase;

/**
 * Id que nao e numero na URL (`/clientes/abc`, `/clientes/create` — o resource usa `novo` —,
 * `/vendas/detalhes/unico/xyz`) ia ao banco como esta: o Postgres recusa o texto numa coluna
 * bigint (SQLSTATE 22P02) e a pessoa via erro 500 ou "Ocorreu um erro inesperado". O certo e
 * "pagina nao encontrada" (404), sem consultar o banco com o valor invalido.
 *
 * Tres caminhos: o route-model binding dos models do BaseModel, o dos models fora dele (Usuario)
 * e o parametro cru `{id}` das vendas. O id numerico de outra rede continua invisivel.
 */
class IdInvalidoNaRotaTest extends TestCase
{
    use CriaTenant;
    use RefreshDatabase;

    /** @var list<array<int, mixed>> */
    private array $bindingsConsultados = [];

    private function registrarConsultas(): void
    {
        DB::listen(function (QueryExecuted $consulta): void {
            $this->bindingsConsultados[] = $consulta->bindings;
        });
    }

    private function assertNenhumaConsultaCom(string $valor): void
    {
        foreach ($this->bindingsConsultados as $bindings) {
            $this->assertNotContains($valor, $bindings, "O valor \"{$valor}\" nao pode chegar ao banco.");
        }
    }

    private function criarCliente(Rede $rede, string $nome = 'Maria Fernandes'): Cliente
    {
        return ClienteFactory::new()->create(['rede_id' => $rede->id, 'nome' => $nome]);
    }

    /** @param array{rede: Rede, empresa: Empresa, usuario: Usuario} $contexto */
    private function criarVendaUnica(array $contexto): Agendamento
    {
        $rede = $contexto['rede']->id;
        $empresa = $contexto['empresa']->id;
        $cliente = $this->criarCliente($contexto['rede'], 'Cliente da Venda');
        $servico = ServicoFactory::new()->avulso()->create(['rede_id' => $rede, 'valor' => 80.00]);

        $agendamento = AgendamentoFactory::new()->create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'cliente_id' => $cliente->id,
            'servico_id' => $servico->id,
            'atendente_id' => $contexto['usuario']->id,
        ]);
        $pagamento = PagamentoFactory::new()->aPrazo()->create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'cliente_id' => $cliente->id,
            'agendamento_id' => $agendamento->id,
            'valor_total' => 80.00,
        ]);
        ParcelaPagamentoFactory::new()->pendente()->create([
            'rede_id' => $rede,
            'empresa_id' => $empresa,
            'pagamento_id' => $pagamento->id,
            'valor' => 80.00,
        ]);

        return $agendamento;
    }

    // ─── BINDING DE MODEL DO BASEMODEL (Cliente) ──────────────────────────

    public function test_cliente_com_id_que_nao_e_numero_responde_pagina_nao_encontrada(): void
    {
        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $this->get('/clientes/abc')->assertNotFound();
        $this->get('/clientes/abc/editar')->assertNotFound();
        $this->put('/clientes/abc', ['nome' => 'Qualquer'])->assertNotFound();
        $this->delete('/clientes/abc')->assertNotFound();

        $this->assertNenhumaConsultaCom('abc');
    }

    public function test_clientes_create_responde_pagina_nao_encontrada(): void
    {
        // O resource usa `clientes/novo`; `create` cai no `clientes/{cliente}`.
        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $this->get('/clientes/create')->assertNotFound();

        $this->assertNenhumaConsultaCom('create');
    }

    public function test_cliente_com_id_numerico_valido_continua_abrindo_a_ficha(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $cliente = $this->criarCliente($contexto['rede']);

        $this->get("/clientes/{$cliente->id}")
            ->assertOk()
            ->assertSee('Maria Fernandes');
    }

    public function test_cliente_de_outra_rede_continua_pagina_nao_encontrada(): void
    {
        $outra = $this->criarRede('B');
        $clienteDeOutraRede = $this->criarCliente($outra['rede'], 'Cliente da Rede B');

        $this->criarRedeAutenticada();

        $this->get("/clientes/{$clienteDeOutraRede->id}")
            ->assertNotFound()
            ->assertDontSee('Cliente da Rede B');
        $this->delete("/clientes/{$clienteDeOutraRede->id}")->assertNotFound();

        $this->assertNotNull(Cliente::withoutGlobalScopes()->find($clienteDeOutraRede->id));
    }

    public function test_numero_maior_que_o_bigint_responde_pagina_nao_encontrada(): void
    {
        // Numero que estoura o bigint tambem derrubava a consulta (SQLSTATE 22003).
        $this->criarRedeAutenticada();

        $this->get('/clientes/99999999999999999999')->assertNotFound();
        $this->get('/vendas/detalhes/unico/99999999999999999999')->assertNotFound();
    }

    // ─── BINDING DE MODEL FORA DO BASEMODEL (Usuario) ─────────────────────

    public function test_usuario_com_id_que_nao_e_numero_responde_pagina_nao_encontrada(): void
    {
        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $this->get('/usuarios/abc/editar')->assertNotFound();
        $this->delete('/usuarios/abc')->assertNotFound();
        $this->post('/usuarios/abc/reativar')->assertNotFound();

        $this->assertNenhumaConsultaCom('abc');
    }

    public function test_usuario_com_id_numerico_valido_continua_abrindo_a_edicao(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $funcionario = $this->criarUsuarioComum($contexto['rede'], $contexto['empresa']);

        $this->get("/usuarios/{$funcionario->id}/editar")
            ->assertOk()
            ->assertSee($funcionario->email);
    }

    public function test_usuario_de_outra_rede_continua_pagina_nao_encontrada(): void
    {
        $outra = $this->criarRede('B');

        $this->criarRedeAutenticada();

        $this->get("/usuarios/{$outra['usuario']->id}/editar")->assertNotFound();
        $this->delete("/usuarios/{$outra['usuario']->id}")->assertNotFound();

        $this->assertNotNull(Usuario::withoutGlobalScopes()->find($outra['usuario']->id));
    }

    public function test_perfil_de_acesso_com_id_que_nao_e_numero_responde_pagina_nao_encontrada(): void
    {
        // PerfilAcesso estende o Role do Spatie, nao o BaseModel.
        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $this->get('/perfis-acesso/abc')->assertNotFound();
        $this->get('/perfis-acesso/abc/editar')->assertNotFound();

        $this->assertNenhumaConsultaCom('abc');
    }

    // ─── PARAMETRO CRU `{id}` (vendas) ────────────────────────────────────

    public function test_venda_com_id_que_nao_e_numero_responde_pagina_nao_encontrada(): void
    {
        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $this->get('/vendas/detalhes/unico/xyz')->assertNotFound();
        $this->get('/vendas/detalhes/etapas/xyz')->assertNotFound();
        $this->get('/vendas/recibo/produto/xyz')->assertNotFound();

        $this->assertNenhumaConsultaCom('xyz');
    }

    public function test_venda_com_id_numerico_valido_continua_abrindo_os_detalhes(): void
    {
        $contexto = $this->criarRedeAutenticada();
        $agendamento = $this->criarVendaUnica($contexto);

        $this->get("/vendas/detalhes/unico/{$agendamento->id}")
            ->assertOk()
            ->assertSee('Cliente da Venda');
    }

    public function test_venda_de_outra_rede_continua_inalcancavel(): void
    {
        $outra = $this->criarRede('B');
        $vendaDeOutraRede = $this->criarVendaUnica($outra);

        $this->criarRedeAutenticada();

        // O escopo de rede nao acha a venda: pagina nao encontrada (o `tratarErro` repassa o
        // ModelNotFoundException), sem a ficha nem o PDF — e sem log de "erro inesperado".
        $this->get("/vendas/detalhes/unico/{$vendaDeOutraRede->id}")
            ->assertNotFound()
            ->assertDontSee('Cliente da Venda')
            ->assertSee('Não encontramos esta página');
        $this->get("/vendas/recibo/unico/{$vendaDeOutraRede->id}")
            ->assertNotFound();
    }

    public function test_registro_nao_encontrado_em_json_nao_expoe_o_model(): void
    {
        $this->criarRedeAutenticada();

        $resposta = $this->getJson('/clientes/987654321')->assertNotFound();

        $this->assertSame(['message' => 'Página não encontrada.'], $resposta->json());
        $this->assertStringNotContainsString('App\\', $resposta->getContent());
    }

    // ─── VARREDURA: TODA ROTA COM ID NA URL ───────────────────────────────

    public function test_toda_rota_com_id_na_url_responde_pagina_nao_encontrada_a_texto(): void
    {
        // Parametros que sao texto de proposito (ou que nao chegam ao banco) ficam de fora.
        $parametrosDeTexto = ['token', 'chave', 'path', 'hash'];
        $rotasForaDaVarredura = [
            // Link assinado: o `signed` responde antes, e o id so e comparado ao do usuario logado.
            'verificacao.verificar',
        ];

        $this->criarRedeAutenticada();
        $this->registrarConsultas();

        $falhas = [];
        $conferidas = 0;

        foreach (Route::getRoutes() as $rota) {
            $parametros = $rota->parameterNames();

            if ($parametros === []
                || in_array($rota->getName(), $rotasForaDaVarredura, true)
                || array_intersect($parametros, $parametrosDeTexto) !== []) {
                continue;
            }

            // `{tipo}` das vendas e uma lista fechada: vai um valor valido, so o id e invalido.
            $uri = preg_replace(['/\{tipo\}/', '/\{[^}]+\}/'], ['unico', 'abc'], $rota->uri());
            $metodo = collect($rota->methods())->first(fn (string $m): bool => $m !== 'HEAD');

            $status = $this->call($metodo, '/'.$uri)->getStatusCode();
            $conferidas++;

            if ($status !== 404) {
                $falhas[] = "{$metodo} /{$uri} respondeu {$status}";
            }
        }

        $this->assertGreaterThan(50, $conferidas, 'A varredura deveria alcancar as rotas com id.');
        $this->assertSame([], $falhas, "Rotas com id invalido que nao responderam 404:\n".implode("\n", $falhas));
        $this->assertNenhumaConsultaCom('abc');
    }

    // ─── BINDING ESCOPADO (pai/filho) ─────────────────────────────────────

    public function test_binding_escopado_recusa_id_do_filho_que_nao_e_numero_sem_consultar(): void
    {
        // Nenhuma rota usa `scopeBindings()` hoje; a guarda vale para quando usar.
        $contexto = $this->criarRedeAutenticada();
        /** @var Produto $produto */
        $produto = ProdutoFactory::new()->create(['rede_id' => $contexto['rede']->id]);
        $this->registrarConsultas();

        $this->assertNull($produto->resolveChildRouteBinding('arquivo', 'abc', null));
        $this->assertNenhumaConsultaCom('abc');
        $this->assertNull((new Arquivo)->resolveRouteBinding('abc'));
    }
}
