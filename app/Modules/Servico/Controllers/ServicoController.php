<?php

declare(strict_types=1);

namespace App\Modules\Servico\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Servico\DTOs\ServicoData;
use App\Modules\Servico\Models\Servico;
use App\Modules\Servico\Requests\SalvarServicoRequest;
use App\Modules\Servico\Services\ServicoService;
use App\Support\Busca;
use App\Traits\{SincronizaImagemUnica, TratamentoErros};
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\View\View;

class ServicoController extends Controller
{
    use SincronizaImagemUnica, TratamentoErros;

    public function __construct(private ServicoService $service) {}

    public function index(Request $request): View|RedirectResponse
    {
        try {
            $this->authorize('viewAny', Servico::class);
            $filtros = $request->only(['q', 'tipo', 'valor_min', 'valor_max', 'duracao_min', 'duracao_max']);
            $servicos = $this->service->listar($filtros);

            return view('servico::index', compact('servicos', 'filtros'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar serviços');
        }
    }

    public function create(): View|RedirectResponse
    {
        try {
            $this->authorize('create', Servico::class);

            return view('servico::create');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de serviço');
        }
    }

    public function store(SalvarServicoRequest $request): RedirectResponse
    {
        try {
            $servico = $this->service->criar(ServicoData::from($request->validated()));
            $this->sincronizarImagem($servico, $request);

            return redirect()->route('servicos.index')->with('sucesso', 'Serviço criado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao criar serviço');
        }
    }

    public function show(Request $request, Servico $servico): View|RedirectResponse
    {
        try {
            $this->authorize('view', $servico);

            // Agendamentos e vendas em etapas (cliente, atendente) sao dado da agenda: so com
            // `agendamento.ver`, a mesma permissao das Policies de agenda e de venda em etapas.
            $verAgendamentos = (bool) $request->user()?->can('viewAny', Agendamento::class);

            $agendamentos = $verAgendamentos
                ? $servico->agendamentos()
                    ->with(['cliente', 'atendente'])
                    ->orderByDesc('inicio')
                    ->paginate(10, pageName: 'pageAgenda')
                : null;

            $vendasEtapas = $verAgendamentos && $servico->isEtapas()
                ? $servico->vendasEtapas()
                    ->with('cliente')
                    ->orderByDesc('created_at')
                    ->paginate(10, pageName: 'pageEtapas')
                : null;

            return view('servico::show', compact('servico', 'agendamentos', 'vendasEtapas'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao exibir serviço');
        }
    }

    public function edit(Servico $servico): View|RedirectResponse
    {
        try {
            $this->authorize('update', $servico);

            return view('servico::edit', compact('servico'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar edição de serviço');
        }
    }

    public function update(SalvarServicoRequest $request, Servico $servico): RedirectResponse
    {
        try {
            $this->authorize('update', $servico);
            $servico = $this->service->atualizar($servico, ServicoData::from($request->validated()));
            $this->sincronizarImagem($servico, $request);

            return redirect()->route('servicos.index')->with('sucesso', 'Serviço atualizado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao atualizar serviço');
        }
    }

    public function destroy(Servico $servico): RedirectResponse
    {
        try {
            $this->authorize('delete', $servico);
            $this->service->excluir($servico);

            return redirect()->route('servicos.index')->with('sucesso', 'Serviço excluído com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao excluir serviço');
        }
    }

    public function buscar(Request $request): JsonResponse
    {
        $this->authorize('buscar', Servico::class);

        $q = $request->query('q', '');

        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $servicos = Servico::whereLike('nome', Busca::termo($q))
            ->with('arquivoPrincipal')
            ->limit(10)
            ->get(['id', 'nome', 'tipo', 'duracao', 'valor', 'qtd_etapas'])
            ->map(fn (Servico $s) => [
                'id' => $s->id,
                'nome' => $s->nome,
                'tipo' => $s->tipo,
                'duracao' => $s->duracao,
                'valor' => $s->valor,
                'qtd_etapas' => $s->qtd_etapas,
                'imagem_thumb_url' => $s->imagem_thumb_url,
            ]);

        return response()->json($servicos);
    }
}
