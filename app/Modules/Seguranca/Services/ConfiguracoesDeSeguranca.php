<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Services;

use App\Modules\Auth\Enums\ResultadoCodigo;
use App\Modules\Auth\Services\DoisFatoresService;
use App\Modules\Seguranca\Configuracoes\{CatalogoDeSeguranca, ItemDeSeguranca};
use App\Modules\Seguranca\Enums\{OrigemDoBloqueio, ResultadoConfirmacao};
use App\Modules\Seguranca\Exceptions\{CodigoRecusadoNasConfiguracoes, ContaBloqueadaNasConfiguracoes};
use App\Modules\Usuario\Models\Usuario;
use Illuminate\Support\Facades\{DB, Log, RateLimiter};
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Mudar um item de Seguranca > Configuracoes (spec 8.3). A alcada (Admin da propria rede) ja
 * passou no Request; aqui ficam as recusas, na ordem da spec, e a gravacao. A rede e sempre a
 * do autor — nunca vem da URL nem do corpo.
 *
 * So o codigo do app autenticador vale: a senha e o codigo de recuperacao nao chegam aqui (o
 * Request recusa o formato), e esta exigencia NAO obedece a CONFIRMACAO_IDENTIDADE_MODO — e
 * regra do produto, nao interruptor de operacao.
 */
class ConfiguracoesDeSeguranca
{
    public const MSG_SEMPRE_ATIVA = 'Esta configuração é padrão do sistema e não pode ser alterada.';

    public const MSG_SEM_DOIS_FATORES = 'Para mudar as configurações de segurança, ative a verificação em duas etapas na sua conta.';

    public const MSG_CODIGO_INVALIDO = 'Código inválido. Confira o horário do celular e tente o código atual do aplicativo.';

    public const MSG_CODIGO_JA_USADO = 'Esse código já foi usado. Espere o aplicativo mostrar o próximo (até 30 segundos).';

    public function __construct(
        private readonly CatalogoDeSeguranca $catalogo,
        private readonly DoisFatoresService $doisFatores,
        private readonly ConfirmacaoDeIdentidade $confirmacao,
    ) {}

    /**
     * Codigo errado soma no contador da confirmacao de identidade (por conta); o 5o bloqueia a
     * conta. Um acerto zera o contador. Item sempre ativo e autor sem 2FA nao sao erro de codigo
     * e nao contam.
     *
     * @throws ValidationException item sempre ativo ou autor sem 2FA
     * @throws CodigoRecusadoNasConfiguracoes codigo recusado (traz as tentativas restantes)
     * @throws ContaBloqueadaNasConfiguracoes o erro que esgotou as tentativas
     * @throws NotFoundHttpException chave fora do catalogo
     */
    /** @return array{item: ItemDeSeguranca, mudou: bool} */
    public function alterar(Usuario $autor, string $chave, bool $ativa, string $codigo): array
    {
        $item = $this->catalogo->item($chave) ?? abort(404);

        if ($item->sempreAtivo()) {
            throw ValidationException::withMessages(['configuracao' => self::MSG_SEMPRE_ATIVA]);
        }

        if (! $autor->temDoisFatoresAtivo()) {
            throw ValidationException::withMessages(['configuracao' => self::MSG_SEM_DOIS_FATORES]);
        }

        // Consome o passo do codigo mesmo que o estado ja seja o pedido (spec 8.3, passos 4 e 5).
        $resultado = $this->doisFatores->conferirCodigo($autor, $codigo);

        if ($resultado !== ResultadoCodigo::Valido) {
            // So ids: nem o codigo, nem IP, nem dado pessoal.
            Log::channel(config('seguranca.log_canal'))->warning('Codigo recusado ao mudar configuracao de seguranca', [
                'evento' => 'seguranca.configuracao_codigo_recusado',
                'usuario_id' => $autor->id,
                'rede_id' => $autor->rede_id,
                'chave' => $chave,
            ]);

            if ($this->confirmacao->registrarErroDeCodigo($autor, OrigemDoBloqueio::Configuracoes) === ResultadoConfirmacao::Estourada) {
                throw new ContaBloqueadaNasConfiguracoes;
            }

            throw CodigoRecusadoNasConfiguracoes::comRestantes(
                $resultado === ResultadoCodigo::JaUsado ? self::MSG_CODIGO_JA_USADO : self::MSG_CODIGO_INVALIDO,
                $this->confirmacao->tentativasRestantes($autor),
            );
        }

        RateLimiter::clear(ConfirmacaoDeIdentidade::chaveDasTentativas($autor));

        $rede = $autor->rede;

        // Mesmo estado: sucesso sem gravar, sem trilha e sem aviso.
        if ($item->ativo($rede) === $ativa) {
            return ['item' => $item, 'mudou' => false];
        }

        DB::transaction(fn () => $item->definir($rede, $ativa));

        return ['item' => $item, 'mudou' => true];
    }
}
