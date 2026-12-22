<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Console;

use App\Modules\Seguranca\Configuracoes\Itens\ComputadorAutorizado;
use App\Modules\Tenant\Models\Rede;
use Illuminate\Console\Command;

/**
 * Saida de emergencia do suporte (ADR-0035): desliga a exigencia de computador autorizado de uma
 * rede — o Admin perdeu o acesso ao e-mail e nao tem nenhum computador autorizado, ou a equipe
 * inteira parou. As autorizacoes ficam guardadas: se o Admin ligar de novo, voltam a valer.
 *
 * O motivo (numero do chamado, como a identidade foi conferida) e o operador vao para a trilha;
 * os Admins da rede recebem o aviso por e-mail.
 */
class DesligarComputadorAutorizado extends Command
{
    protected $signature = 'seguranca:desligar-computador-autorizado
                            {rede : Numero (id) da rede}
                            {--motivo= : Por que (chamado, como a identidade foi conferida) — obrigatorio}
                            {--operador= : Quem do suporte esta rodando (padrao: usuario do sistema)}';

    protected $description = 'Suporte: desliga a exigência de computador autorizado de uma rede (ex.: Admin trancado do lado de fora).';

    public function handle(ComputadorAutorizado $item): int
    {
        $motivo = trim((string) $this->option('motivo'));

        if ($motivo === '') {
            $this->error('Informe o motivo com --motivo (ex.: "Chamado 123, identidade conferida por vídeo").');

            return self::FAILURE;
        }

        $id = $this->argument('rede');
        $rede = is_numeric($id) ? Rede::query()->find((int) $id) : null;

        if ($rede === null) {
            $this->error('Nenhuma rede com esse número.');

            return self::FAILURE;
        }

        if (! $item->ativo($rede)) {
            $this->warn("A rede {$rede->nome} não exige computador autorizado.");

            return self::FAILURE;
        }

        if (! $this->confirm("Desligar a exigência de computador autorizado da rede {$rede->nome} (#{$rede->id})?")) {
            $this->line('Nada foi alterado.');

            return self::FAILURE;
        }

        $operador = trim((string) $this->option('operador')) ?: (get_current_user() ?: 'desconhecido');
        $item->desligarPeloSuporte($rede, $motivo, $operador);

        $this->info('Exigência desligada. A equipe volta a entrar de qualquer computador; os Admins foram avisados por e-mail.');

        return self::SUCCESS;
    }
}
