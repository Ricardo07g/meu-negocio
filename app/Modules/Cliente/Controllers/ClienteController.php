<?php

declare(strict_types=1);

namespace App\Modules\Cliente\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Cliente\DTOs\ClienteData;
use App\Modules\Cliente\Models\Cliente;
use App\Modules\Cliente\Requests\SalvarClienteRequest;
use App\Modules\Cliente\Services\ClienteService;
use App\Modules\Pagamento\Models\Pagamento;
use App\Support\{Busca, PlanoVigente};
use App\Traits\{SincronizaImagemUnica, TratamentoErros};
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\View\View;

class ClienteController extends Controller
{
    use SincronizaImagemUnica, TratamentoErros;

    public function __construct(private ClienteService $service) {}

    public function index(Request $request): View|RedirectResponse
    {
        try {
            $this->authorize('viewAny', Cliente::class);

            // "Situacao financeira" diz quem deve: mesma regra da aba Pagamentos da ficha
            // (`pagamento.ver` + financeiro no plano). Sem ela, o filtro nao aparece nem se aplica.
            $podeFiltrarFinanceiro = $request->user()->can('pagamento.ver')
                && (bool) PlanoVigente::resolver()?->tem_financeiro;
            $campos = ['q', 'atividade', 'aniversariantes', 'com_whatsapp'];
            if ($podeFiltrarFinanceiro) {
                $campos[] = 'situacao_financeira';
            }
            $filtros = $request->only($campos);
            $clientes = $this->service->listar($filtros);

            return view('cliente::index', compact('clientes', 'filtros', 'podeFiltrarFinanceiro'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar clientes');
        }
    }

    public function create(): View|RedirectResponse
    {
        try {
            $this->authorize('create', Cliente::class);

            return view('cliente::create');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de cliente');
        }
    }

    public function store(SalvarClienteRequest $request): RedirectResponse
    {
        try {
            $cliente = $this->service->criar(ClienteData::from($request->validated()));
            $this->sincronizarImagem($cliente, $request);

            return redirect()->route('clientes.index')->with('sucesso', 'Cliente criado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao criar cliente');
        }
    }

    public function show(Request $request, Cliente $cliente): View|RedirectResponse
    {
        try {
            $this->authorize('view', $cliente);

            // O historico do cliente segue a permissao de cada area, nao a do cadastro:
            // vendas em etapas e agendamentos com `agendamento.ver` (as Policies de venda e
            // agenda usam a mesma); pagamentos com `pagamento.ver` e o financeiro no plano.
            $usuario = $request->user();
            $verAgendamentos = (bool) $usuario?->can('viewAny', Agendamento::class);
            $verPagamentos = (bool) $usuario?->can('viewAny', Pagamento::class)
                && (bool) PlanoVigente::resolver()?->tem_financeiro;

            $relacoes = [];
            if ($verAgendamentos) {
                array_push($relacoes, 'vendasEtapas.servico', 'vendasEtapas.atendente', 'agendamentos.servico', 'agendamentos.atendente');
            }
            if ($verPagamentos) {
                $relacoes[] = 'pagamentos.agendamento.servico';
            }
            $cliente->load($relacoes);

            return view('cliente::show', compact('cliente', 'verAgendamentos', 'verPagamentos'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao exibir cliente');
        }
    }

    public function edit(Cliente $cliente): View|RedirectResponse
    {
        try {
            $this->authorize('update', $cliente);

            return view('cliente::edit', compact('cliente'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar edição de cliente');
        }
    }

    public function update(SalvarClienteRequest $request, Cliente $cliente): RedirectResponse
    {
        try {
            $this->authorize('update', $cliente);
            $cliente = $this->service->atualizar($cliente, ClienteData::from($request->validated()));
            $this->sincronizarImagem($cliente, $request);

            return redirect()->route('clientes.index')->with('sucesso', 'Cliente atualizado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao atualizar cliente');
        }
    }

    public function destroy(Cliente $cliente): RedirectResponse
    {
        try {
            $this->authorize('delete', $cliente);
            $this->service->excluir($cliente);

            return redirect()->route('clientes.index')->with('sucesso', 'Cliente excluído com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao excluir cliente');
        }
    }

    public function buscar(Request $request): JsonResponse
    {
        // A busca serve o cadastro, a venda e a agenda (ver ClientePolicy::buscar). A ficha
        // completa (CPF, nascimento, endereco) so vai a quem ve clientes; quem so agenda
        // recebe o necessario para escolher.
        $this->authorize('buscar', Cliente::class);
        $fichaCompleta = (bool) $request->user()?->can('viewAny', Cliente::class);

        $q = $request->query('q', '');

        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $clientes = Cliente::whereLike('nome', Busca::termo($q))
            ->orWhereLike('telefone', Busca::termo($q))
            ->when($fichaCompleta, fn ($query) => $query->with('arquivoPrincipal'))
            ->limit(10)
            ->get()
            ->map(fn (Cliente $c) => $fichaCompleta ? $c->dadosParaCard() : $c->dadosParaEscolha());

        return response()->json($clientes);
    }
}
