<?php

declare(strict_types=1);

namespace App\Modules\Usuario\Controllers;

use App\Exceptions\NegocioException;
use App\Http\Controllers\Controller;
use App\Modules\PerfilAcesso\Models\PerfilAcesso;
use App\Modules\Usuario\DTOs\UsuarioData;
use App\Modules\Usuario\Models\Usuario;
use App\Modules\Usuario\Requests\SalvarUsuarioRequest;
use App\Modules\Usuario\Services\UsuarioService;
use App\Support\PlanoVigente;
use App\Traits\{SincronizaImagemUnica, TratamentoErros};
use Illuminate\Http\{JsonResponse, RedirectResponse, Request};
use Illuminate\Support\Collection;
use Illuminate\View\View;

class UsuarioController extends Controller
{
    use SincronizaImagemUnica, TratamentoErros;

    public function __construct(private UsuarioService $service) {}

    public function index(): View|RedirectResponse
    {
        try {
            $this->authorize('viewAny', Usuario::class);
            $usuarios = $this->service->listar();

            // Assentos sao da licenca da unidade em contexto, nao da rede.
            $empresa = PlanoVigente::empresa();
            $maxUsuarios = (int) ($empresa?->plano->max_usuarios ?? 0);
            $atualUsuarios = $empresa?->contarUsuarios() ?? 0;
            $limite = [
                'atual' => $atualUsuarios,
                'maximo' => $maxUsuarios,
                'atingido' => $atualUsuarios >= $maxUsuarios,
            ];

            $resumoDoisFatores = auth()->user()->can('configurarSeguranca', auth()->user()->rede)
                ? $this->service->resumoDoisFatores()
                : null;

            // Quantos agendamentos marcados cada um tem: o interruptor avisa antes de inativar. O
            // Admin conta a rede toda; quem nao e Admin, so as unidades que ve.
            $futuros = $this->service->agendamentosFuturosPorUsuario(
                collect($usuarios->items())->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
                todaARede: (bool) auth()->user()?->ehAdminDoSistema(),
            );

            return view('usuario::index', compact('usuarios', 'limite', 'resumoDoisFatores', 'futuros'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao listar usuários');
        }
    }

    public function create(): View|RedirectResponse
    {
        try {
            $this->authorize('create', Usuario::class);
            $papeis = $this->papeisAtribuiveis();
            $empresas = $this->pessoa()->unidadesAcessiveis();

            return view('usuario::create', compact('papeis', 'empresas'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar formulário de usuário');
        }
    }

    public function store(SalvarUsuarioRequest $request): RedirectResponse
    {
        try {
            // O perfil escolhido tambem passa pela policy: o Admin so um Admin atribui.
            $this->authorize('create', [Usuario::class, (string) $request->validated('papel')]);
            $rede = $request->user()->rede;
            $usuario = $this->service->criar($rede, UsuarioData::from($request->validated()));
            $this->sincronizarImagem($usuario, $request);

            return redirect()->route('usuarios.index')->with('sucesso', 'Usuário criado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao criar usuário');
        }
    }

    public function edit(Usuario $usuario): View|RedirectResponse
    {
        try {
            $this->authorize('update', $usuario);
            $papeis = $this->papeisAtribuiveis();
            $empresas = $this->pessoa()->unidadesAcessiveis();
            $empresasSelecionadas = $usuario->empresas()->pluck('empresas.id')->all();
            $tambemAcessa = $usuario->unidadesForaDoAlcanceDe($this->pessoa())->pluck('nome')->all();

            return view('usuario::edit', compact('usuario', 'papeis', 'empresas', 'empresasSelecionadas', 'tambemAcessa'));
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar edição de usuário');
        }
    }

    public function update(SalvarUsuarioRequest $request, Usuario $usuario): RedirectResponse
    {
        try {
            $this->authorize('update', $usuario);
            if ($request->filled('papel')) {
                $this->authorize('alterarPapel', [$usuario, (string) $request->input('papel')]);
            }
            if ($request->filled('password') || $request->input('email') !== $usuario->email) {
                $this->authorize('trocarAcesso', $usuario);
            }
            $usuario = $this->service->atualizar($usuario, UsuarioData::from($request->validated()));
            $this->sincronizarImagem($usuario, $request);

            return redirect()->route('usuarios.index')->with('sucesso', 'Usuário atualizado com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao atualizar usuário');
        }
    }

    public function destroy(Usuario $usuario): RedirectResponse
    {
        try {
            $this->authorize('delete', $usuario);
            $autor = auth()->user();
            $this->service->excluir($autor instanceof Usuario ? $autor : $usuario, $usuario);

            return redirect()->route('usuarios.index')->with('sucesso', 'Usuário excluído com sucesso.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao excluir usuário');
        }
    }

    /**
     * O interruptor da lista (ADR-0038): JSON para a pagina trocar o estado sem recarregar. As
     * recusas (a si mesmo, ultimo Admin ativo) voltam 422 com a mensagem.
     */
    public function ativo(Request $request, Usuario $usuario): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $usuario);
        $ativo = (bool) $request->validate(['ativo' => ['required', 'boolean']])['ativo'];
        $autor = $request->user();
        abort_unless($autor instanceof Usuario, 403);

        try {
            $this->service->definirAtivo($autor, $usuario, $ativo);
        } catch (NegocioException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao ativar ou inativar usuário');
        }

        return response()->json([
            'ativo' => $ativo,
            'mensagem' => $ativo ? "Conta de {$usuario->nome} ativada de novo." : "Conta de {$usuario->nome} inativada.",
        ]);
    }

    private function pessoa(): Usuario
    {
        /** @var Usuario $pessoa */
        $pessoa = auth()->user();

        return $pessoa;
    }

    /**
     * Perfis visiveis a rede (escopo) que quem esta logado pode entregar: sem ser Admin,
     * o Admin nao aparece (a policy recusaria).
     *
     * @return Collection<int, string>
     */
    private function papeisAtribuiveis(): Collection
    {
        $perfis = PerfilAcesso::with('permissions')->orderBy('name')->get();

        // Quem nao e Admin nao entrega o perfil Admin nem perfil que da ou aprova desconto
        // (UsuarioPolicy): a lista nao oferece o que a rota recusaria.
        if (request()->user()->cannot('atribuirAdmin', Usuario::class)) {
            $perfis = $perfis->reject(fn (PerfilAcesso $perfil) => $perfil->name === PerfilAcesso::ADMIN || $perfil->temPoderSobreDesconto());
        }

        return $perfis->pluck('name')->values();
    }
}
