<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Seguranca\Enums\{MotivoTrocaDeSenha, OrigemDoBloqueio, ResultadoConfirmacao, TipoAviso};
use App\Modules\Seguranca\Requests\TrocarSenhaRequest;
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, BloqueioDeConta, ConfirmacaoDeIdentidade, SuspensaoDeConta, TrocaDeSenha};
use App\Modules\Usuario\Models\Usuario;
use App\Traits\TratamentoErros;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Support\Facades\{Auth, Hash, RateLimiter};
use Illuminate\View\View;

/**
 * Tela "Crie uma senha nova" (spec 2026-12-21, 8.4): onde o `exigir.troca.senha` leva quem
 * precisa trocar, e onde a faixa de aviso leva quem quer trocar antes. Sem motivo nem aviso, volta
 * ao inicio: a troca voluntaria segue no Meu Perfil, que pede so a senha atual (ADR-0038).
 *
 * Mesmas protecoes do resto do sistema: a senha atual errada soma no contador da conta (o 5o erro
 * encerra a sessao e bloqueia por 10 minutos); a troca vai para a trilha (com o motivo), manda o
 * e-mail "Senha alterada" ao dono e derruba as outras sessoes (`auth.session`).
 */
class TrocaDeSenhaController extends Controller
{
    use TratamentoErros;

    public const MSG_SUCESSO = 'Senha trocada. Use a senha nova a partir de agora, inclusive no celular e em outros computadores.';

    public const MSG_SENHA_ATUAL = 'A senha atual está incorreta.';

    public function __construct(
        private readonly TrocaDeSenha $trocaDeSenha,
        private readonly ConfirmacaoDeIdentidade $confirmacao,
        private readonly BloqueioDeConta $bloqueio,
        private readonly AvisosDeSeguranca $avisos,
    ) {}

    public function mostrar(Request $request): View|RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            if (! $this->trocaDeSenha->podeTrocar($usuario)) {
                return redirect()->route('dashboard');
            }

            $limite = (int) config('seguranca.confirmacao_identidade.tentativas', 5);
            $restantes = $this->confirmacao->tentativasRestantes($usuario);

            return view('seguranca::trocar-senha', [
                'texto' => $this->texto($usuario),
                // Sem motivo, a pessoa veio pela faixa (troca antecipada, opcional): ganha o "Voltar".
                'opcional' => $this->trocaDeSenha->motivo($usuario) === null,
                // So depois de um erro: a tela nao assusta quem chega pela primeira vez.
                'restantes' => $restantes < $limite ? $restantes : null,
            ]);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao carregar a troca de senha');
        }
    }

    public function salvar(TrocarSenhaRequest $request): RedirectResponse
    {
        try {
            /** @var Usuario $usuario */
            $usuario = $request->user();

            if (! $this->trocaDeSenha->podeTrocar($usuario)) {
                return redirect()->route('dashboard');
            }

            if (! Hash::check((string) $request->input('senha_atual'), (string) $usuario->password)) {
                return $this->recusarSenhaAtual($request, $usuario);
            }

            $motivo = $this->trocaDeSenha->motivo($usuario);

            $usuario->update(['password' => Hash::make((string) $request->input('password'))]);
            // Acertou a senha atual: o contador da conta zera, como num acerto da confirmacao.
            RateLimiter::clear(ConfirmacaoDeIdentidade::chaveDasTentativas($usuario));
            RegistroDeAcessos::senhaAlterada($usuario, $usuario, $motivo);
            // Se nao foi o dono (alguem com a senha dele), o e-mail o avisa: o "Esqueci minha senha"
            // devolve a conta e derruba a sessao do intruso.
            $this->avisos->avisarUsuario($usuario, TipoAviso::SenhaAlterada);

            return redirect()->intended(route('dashboard'))->with('sucesso', self::MSG_SUCESSO);
        } catch (\Throwable $e) {
            return $this->tratarErro($e, 'Erro ao trocar a senha');
        }
    }

    /** O erro soma no contador da conta; o 5o encerra a sessao e bloqueia (como na confirmacao de identidade). */
    private function recusarSenhaAtual(Request $request, Usuario $usuario): RedirectResponse
    {
        if ($this->confirmacao->registrarErroDeCodigo($usuario, OrigemDoBloqueio::TrocaDeSenha) === ResultadoConfirmacao::Estourada) {
            // O estouro daqui nao suspende (ConfirmacaoDeIdentidade::estourar); o banco e lido de novo
            // so por defesa: uma suspensao simultanea por outro caminho mostra a mensagem certa.
            $usuario->refresh();
            $mensagem = $usuario->estaSuspenso() ? SuspensaoDeConta::MENSAGEM : $this->bloqueio->mensagem($usuario, OrigemDoBloqueio::TrocaDeSenha);

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('erro', $mensagem);
        }

        return back()->withErrors(['senha_atual' => self::MSG_SENHA_ATUAL]);
    }

    /** O porque da tela, no tom da faixa: o pedido do Admin, o prazo vencido ou o aviso. */
    private function texto(Usuario $usuario): string
    {
        return match ($this->trocaDeSenha->motivo($usuario)) {
            MotivoTrocaDeSenha::PedidoDoAdmin => 'O administrador da sua rede pediu que toda a equipe crie uma senha nova. É uma medida de segurança.',
            MotivoTrocaDeSenha::Periodica => sprintf(
                'Sua senha tem mais de %1$d dias. Na sua rede, cada pessoa cria uma senha nova a cada %1$d dias.',
                (int) $usuario->rede?->troca_senha_dias,
            ),
            null => (string) $this->trocaDeSenha->aviso($usuario),
        };
    }
}
