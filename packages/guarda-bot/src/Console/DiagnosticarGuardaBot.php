<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Ricardo07g\GuardaBot\{AvaliadorDeRisco, Carimbo, Modo, Turnstile};
use Ricardo07g\GuardaBot\Detectores\Armadilha;

/**
 * `guarda-bot:diagnosticar`: mostra a configuracao efetiva e, com `--ua`,
 * simula o veredito de um POST de formulario vindo daquele User-Agent.
 *
 * Cada capacidade aparece com o proprio modo: o `modo` geral governa so os
 * POSTs publicos (`guarda-bot`), e desliga-lo nao desliga as outras.
 *
 * A simulacao monta um POST "bem comportado" (cabecalhos de navegador,
 * armadilha preenchida corretamente e prova de JavaScript valida), para que o
 * resultado isole o efeito do User-Agent informado.
 */
class DiagnosticarGuardaBot extends Command
{
    protected $signature = 'guarda-bot:diagnosticar {--ua= : User-Agent a simular}';

    protected $description = 'Mostra a configuracao do GuardaBot e simula o veredito de um User-Agent';

    /** Rotulo => chave do modo na config (sem o prefixo `guarda-bot.`). */
    private const MODOS = [
        'Modo' => 'modo',
        'Sinais do navegador' => 'sinais_navegador.modo',
        'Volume' => 'volume.modo',
        'Área logada' => 'area_logada.modo',
    ];

    public function handle(AvaliadorDeRisco $avaliador, Armadilha $armadilha, Carimbo $carimbo): int
    {
        foreach (self::MODOS as $rotulo => $chave) {
            $this->components->twoColumnDetail($rotulo, $this->modo($chave));
        }

        $this->components->twoColumnDetail('Limiar de bloqueio', (string) config('guarda-bot.limiar_bloqueio'));
        $this->components->twoColumnDetail('Turnstile', Turnstile::estaAtivo() ? 'ativo' : 'desligado (sem chaves)');

        foreach ((array) config('guarda-bot.detectores', []) as $detector) {
            $this->components->twoColumnDetail('Detector', class_basename((string) $detector));
        }

        $agente = $this->option('ua');

        if (! is_string($agente) || $agente === '') {
            return self::SUCCESS;
        }

        $veredito = $avaliador->avaliar(Request::create('/', 'POST', [
            (string) config('guarda-bot.armadilha.campo') => '',
            (string) config('guarda-bot.armadilha.campo_tempo') => $armadilha->carimbo(now()->subMinute()->getTimestampMs()),
            (string) config('guarda-bot.sinais_navegador.campo') => $this->provaDeJavaScript($carimbo),
        ], server: [
            'HTTP_USER_AGENT' => $agente,
            'HTTP_ACCEPT_LANGUAGE' => 'pt-BR,pt;q=0.9',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_SEC_FETCH_MODE' => 'navigate',
            'HTTPS' => 'on',
        ]));

        $this->newLine();
        $this->components->twoColumnDetail('Score', $veredito->score.' / limiar '.$veredito->limiar);

        foreach ($veredito->motivos as $motivo => $peso) {
            $this->components->twoColumnDetail('  '.$motivo, '+'.$peso);
        }

        $this->components->twoColumnDetail('Decisao no modo ativo', $veredito->deveBloquear() ? '<fg=red>bloquear</>' : '<fg=green>permitir</>');

        return self::SUCCESS;
    }

    /**
     * Modo efetivo; valor desconhecido aparece junto, para o erro de digitacao
     * nao passar despercebido (ele cai em `observar`).
     */
    private function modo(string $chave): string
    {
        $efetivo = Modo::de($chave)->value;
        $configurado = (string) config("guarda-bot.{$chave}");

        return $configurado === $efetivo ? $efetivo : "{$efetivo} (valor desconhecido: {$configurado})";
    }

    /**
     * Carga do script de um navegador que rodou o JavaScript, sem bandeiras de
     * ambiente nem resumo de interacao. No console nao ha sessao: o carimbo sai
     * sem vinculo e a requisicao simulada tambem nao tem sessao.
     */
    private function provaDeJavaScript(Carimbo $carimbo): string
    {
        $desafio = $carimbo->gerar(tokenDaSessao: '');
        $json = (string) json_encode(['v' => 1, 'd' => $desafio, 'p' => hash('sha256', $desafio)]);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
