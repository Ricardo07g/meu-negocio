<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ricardo07g\GuardaBot\Contratos\{Detector, TemModoProprio};

/**
 * Roda os detectores configurados e transforma os sinais num veredito.
 *
 * Score = soma dos pesos (teto 100). Motivo repetido conta uma vez: dois
 * detectores achando a mesma coisa nao dobram a certeza.
 */
class AvaliadorDeRisco
{
    public function __construct(private readonly Container $container) {}

    /**
     * @param  list<class-string<Detector>>|null  $detectores  null usa `guarda-bot.detectores`
     */
    public function avaliar(Request $request, ?array $detectores = null): Veredito
    {
        $pesos = (array) config('guarda-bot.pesos', []);
        $motivos = [];
        // Mesmos motivos com o peso configurado, como se nada estivesse em observar.
        $seAtivo = [];

        foreach ($this->detectores($detectores ?? (array) config('guarda-bot.detectores', [])) as $detector) {
            $modo = $detector instanceof TemModoProprio ? Modo::de($detector->chaveDoModo()) : Modo::Ativo;

            if ($modo === Modo::Desligado) {
                continue;
            }

            foreach ($detector->avaliar($request) as $sinal) {
                $configurado = max(0, (int) ($pesos[$sinal->motivo] ?? $sinal->peso ?? 0));
                $peso = $modo === Modo::Observar && $detector instanceof TemModoProprio ? 0 : $configurado;

                // Motivo repetido conta uma vez, com o maior peso: a ordem dos
                // detectores nao pode mudar o score.
                $motivos[$sinal->motivo] = max($motivos[$sinal->motivo] ?? 0, $peso);
                $seAtivo[$sinal->motivo] = max($seAtivo[$sinal->motivo] ?? 0, $configurado);
            }
        }

        return new Veredito(
            score: min(100, array_sum($motivos)),
            motivos: $motivos,
            limiar: (int) config('guarda-bot.limiar_bloqueio', 70),
            scoreSeAtivo: min(100, array_sum($seAtivo)),
        );
    }

    /**
     * @param  array<int, string>  $classes
     * @return list<Detector>
     */
    private function detectores(array $classes): array
    {
        $detectores = [];

        foreach ($classes as $classe) {
            $detector = $this->container->make($classe);

            if (! $detector instanceof Detector) {
                throw new InvalidArgumentException(sprintf(
                    'O detector [%s] precisa implementar %s.',
                    $classe,
                    Detector::class,
                ));
            }

            $detectores[] = $detector;
        }

        return $detectores;
    }
}
