<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * O que cada pagina de erro diz e para onde os botoes levam (visual novo, direcao C).
 *
 * Os textos moram aqui, num lugar so: a view `errors/minimal` so desenha. Os botoes funcionam
 * sem JavaScript, e nada aqui consulta o banco ou a pessoa logada — a pagina do 500 precisa abrir
 * justamente quando o banco cai. O "Voltar" so aparece com uma pagina anterior do PROPRIO
 * sistema: endereco de outro site nunca vira link aqui, e sem pagina anterior o botao some em vez
 * de levar ao inicio com o nome errado.
 */
final class PaginaDeErro
{
    /** @var array<int, array{string, string, list<string>}> titulo, explicacao e botoes, na ordem */
    private const PAGINAS = [
        401 => ['Entre para continuar', 'Sua sessão terminou. Entre de novo para seguir de onde parou.', ['entrar']],
        402 => ['Este recurso é do plano Pro', 'Fale com o administrador da conta para liberar.', ['inicio']],
        403 => ['Esta página não está liberada para você', 'Se precisar dela, fale com o administrador da conta.', ['inicio', 'voltar']],
        404 => ['Não encontramos esta página', 'O endereço pode ter mudado, ou o que você procurava foi removido.', ['inicio', 'voltar']],
        419 => ['A página ficou muito tempo aberta', 'Por segurança, ela expirou. Volte e tente de novo; talvez seja preciso preencher outra vez.', ['voltar_tentar', 'inicio']],
        429 => ['Muitas tentativas seguidas', 'Aguarde um minuto e tente de novo.', ['voltar', 'inicio']],
        500 => ['Algo deu errado do nosso lado', 'Não foi nada que você fez. Tente de novo em instantes.', ['tentar', 'inicio']],
        503 => ['Estamos em manutenção', 'O sistema volta em instantes. Tente de novo daqui a pouco.', ['tentar']],
    ];

    /** Erro do pedido sem pagina propria (400, 405, 413...). Os do servidor usam o texto do 500. */
    private const PEDIDO = ['Não foi possível concluir o pedido', 'Volte e tente de novo.', ['voltar', 'inicio']];

    /** @var array<string, array{string, string}> rotulo e icone */
    private const BOTOES = [
        'inicio' => ['Ir para o início', 'casa'],
        'voltar' => ['Voltar à página anterior', 'volta'],
        'voltar_tentar' => ['Voltar e tentar de novo', 'volta'],
        'tentar' => ['Tentar de novo', 'gira'],
        'entrar' => ['Entrar', 'entrar'],
    ];

    /** Mensagens que o Laravel poe sozinho num 403: nao explicam nada a quem le. */
    private const MOTIVOS_GENERICOS = ['', 'This action is unauthorized.', 'Forbidden'];

    /**
     * @param  string|null  $motivo  mensagem da excecao; so o 403 a mostra (o motivo dado pela Policy)
     * @return array{titulo: string, explicacao: string, botoes: list<array{chave: string, rotulo: string, icone: string, href: string}>}
     */
    public static function montar(int $codigo, ?string $motivo, Request $request): array
    {
        [$titulo, $explicacao, $chaves] = self::PAGINAS[$codigo] ?? ($codigo >= 500 ? self::PAGINAS[500] : self::PEDIDO);

        if ($codigo === 403 && ! in_array(trim((string) $motivo), self::MOTIVOS_GENERICOS, true)) {
            $explicacao = trim((string) $motivo);
        }

        $botoes = [];
        foreach ($chaves as $chave) {
            $href = self::destino($chave, $request);
            if ($href === null) {
                continue;
            }
            [$rotulo, $icone] = self::BOTOES[$chave];
            $botoes[] = ['chave' => $chave, 'rotulo' => $rotulo, 'icone' => $icone, 'href' => $href];
        }

        return ['titulo' => $titulo, 'explicacao' => $explicacao, 'botoes' => $botoes];
    }

    /**
     * A pagina de onde a pessoa veio, se for do proprio sistema e nao for a do proprio erro.
     * Primeiro o Referer (o que o navegador mandou), depois a sessao — que nem sempre existe: um
     * endereco sem rota nao passa pelo grupo `web`.
     */
    public static function anterior(Request $request): ?string
    {
        try {
            $anterior = (string) ($request->headers->get('referer')
                ?: ($request->hasSession() ? $request->session()->previousUrl() : ''));
        } catch (Throwable) {
            return null;
        }

        $daqui = $request->getSchemeAndHttpHost();
        $doSistema = $anterior === $daqui || str_starts_with($anterior, $daqui.'/');

        return $doSistema && $anterior !== $request->fullUrl() ? $anterior : null;
    }

    private static function destino(string $chave, Request $request): ?string
    {
        return match ($chave) {
            'inicio' => url('/'),
            'voltar', 'voltar_tentar' => self::anterior($request),
            'tentar' => $request->fullUrl(),
            'entrar' => Route::has('login') ? route('login') : url('/'),
            default => null,
        };
    }
}
