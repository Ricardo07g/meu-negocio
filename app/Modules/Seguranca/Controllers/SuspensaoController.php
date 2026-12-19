<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Seguranca\Enums\TipoAviso;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, SuspensaoDeConta};
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\RedirectResponse;

/** Reativacao de conta suspensa, pela gestao de usuarios (GuardaBot parte 2, fase B). */
class SuspensaoController extends Controller
{
    use TratamentoErros;

    public function __construct(
        private SuspensaoDeConta $suspensao,
        private AvisosDeSeguranca $avisos,
    ) {}

    public function reativar(Usuario $usuario): RedirectResponse
    {
        try {
            $this->authorize('reativar-usuario', $usuario);

            $ator = auth()->user();

            // Falso tambem quando outra requisicao reativou primeiro: ninguem e avisado duas vezes.
            if (! $this->suspensao->reativar($usuario, $ator)) {
                return back()->with('info', 'Esta conta não está suspensa.');
            }

            $this->avisos->avisarAdminsDaRede((int) $usuario->rede_id, TipoAviso::UsuarioReativado, [
                'usuario' => (string) $usuario->nome,
                'link' => route('usuarios.edit', $usuario),
            ], excetoUsuarioId: (int) $ator->getKey());

            return back()->with('sucesso', 'Conta reativada.');
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao reativar a conta');
        }
    }
}
