<?php

declare(strict_types=1);

namespace App\Modules\PerfilAcesso\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\PerfilAcesso\Requests\SalvarPerfilAcessoRequest;
use App\Modules\PerfilAcesso\Services\PerfilAcessoService;
use App\Traits\TratamentoErros;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PerfilAcessoController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private PerfilAcessoService $service,
    ) {}

    public function index(): View|RedirectResponse
    {
        try {
            $this->authorize('viewAny', PerfilAcesso::class);
            $perfis = $this->service->listar();

            return view('perfilacesso::index', compact('perfis'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar perfis de acesso');
        }
    }

    public function create(): View|RedirectResponse
    {
        try {
            $this->authorize('create', PerfilAcesso::class);
            $permissoes = $this->service->permissoesAgrupadas();

            return view('perfilacesso::create', compact('permissoes'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de perfil de acesso');
        }
    }

    public function store(SalvarPerfilAcessoRequest $request): RedirectResponse
    {
        try {
            $limite = (float) ($request->validated('limite_desconto') ?? 0);
            $permissoes = $request->validated('permissoes') ?? [];

            if ($limite > 0 || in_array(PerfilAcesso::APROVAR_DESCONTO, $permissoes, true)) {
                $this->authorize('alterarPoderSobreDesconto', PerfilAcesso::class);
            }

            $this->service->criar(
                $request->user()->rede_id,
                $request->validated('name'),
                $permissoes,
                $limite,
            );

            return redirect()->route('perfis-acesso.index')->with('sucesso', 'Perfil de acesso criado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao criar perfil de acesso');
        }
    }

    public function show(PerfilAcesso $perfilAcesso): View|RedirectResponse
    {
        try {
            $this->authorize('view', $perfilAcesso);
            $perfilAcesso->load('permissions');
            $permissoesAgrupadas = $this->service->agrupar($perfilAcesso->permissions);

            return view('perfilacesso::show', compact('perfilAcesso', 'permissoesAgrupadas'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao exibir perfil de acesso');
        }
    }

    public function edit(PerfilAcesso $perfilAcesso): View|RedirectResponse
    {
        try {
            $this->authorize('update', $perfilAcesso);
            $permissoes = $this->service->permissoesAgrupadas();
            $perfilPermissoes = $perfilAcesso->permissions->pluck('name')->toArray();

            return view('perfilacesso::edit', compact('perfilAcesso', 'permissoes', 'perfilPermissoes'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar edição de perfil de acesso');
        }
    }

    public function update(SalvarPerfilAcessoRequest $request, PerfilAcesso $perfilAcesso): RedirectResponse
    {
        try {
            $this->authorize('update', $perfilAcesso);

            // Sem o campo (tela de quem nao e Admin), o limite fica como esta. Campo enviado vazio
            // (apagou o numero) e zero, como na criacao. Reenviar o mesmo valor nao e mudar; mudar
            // e so do Admin de sistema.
            $limite = array_key_exists('limite_desconto', $request->validated())
                ? round((float) ($request->validated('limite_desconto') ?? 0), 2)
                : null;

            $limiteMudou = $limite !== null && $limite !== round((float) $perfilAcesso->limite_desconto, 2);

            // A permissao de aprovar desconto segue a mesma regra: quem nao e Admin reenvia a que o
            // perfil ja tem (o formulario trava a caixa); dar ou tirar e so do Admin de sistema.
            $permissoes = $request->validated('permissoes') ?? [];
            $aprovacaoMudou = in_array(PerfilAcesso::APROVAR_DESCONTO, $permissoes, true) !== $perfilAcesso->aprovaDesconto();

            if ($limiteMudou || $aprovacaoMudou) {
                $this->authorize('alterarPoderSobreDesconto', PerfilAcesso::class);
            }

            $this->service->atualizar(
                $perfilAcesso,
                $request->validated('name'),
                $permissoes,
                $limite,
            );

            return redirect()->route('perfis-acesso.index')->with('sucesso', 'Perfil de acesso atualizado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao atualizar perfil de acesso');
        }
    }

    public function destroy(PerfilAcesso $perfilAcesso): RedirectResponse
    {
        try {
            $this->authorize('delete', $perfilAcesso);
            $this->service->excluir($perfilAcesso);

            return redirect()->route('perfis-acesso.index')->with('sucesso', 'Perfil de acesso excluído com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao excluir perfil de acesso');
        }
    }
}
