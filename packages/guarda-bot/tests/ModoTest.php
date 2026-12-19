<?php

declare(strict_types=1);

namespace Ricardo07g\GuardaBot\Tests;

use Ricardo07g\GuardaBot\Modo;

class ModoTest extends TestCase
{
    public function test_modo_de_uma_capacidade_desconhecido_cai_em_observar(): void
    {
        config(['guarda-bot.volume.modo' => 'xyz']);

        $this->assertSame(Modo::Observar, Modo::de('volume.modo'));
    }

    public function test_modo_de_uma_capacidade_le_o_valor_configurado(): void
    {
        config(['guarda-bot.volume.modo' => 'ativo']);

        $this->assertSame(Modo::Ativo, Modo::de('volume.modo'));
    }

    public function test_modo_atual_continua_lendo_a_chave_modo(): void
    {
        config(['guarda-bot.modo' => 'desligado']);

        $this->assertSame(Modo::Desligado, Modo::atual());
        $this->assertSame(Modo::atual(), Modo::de('modo'));
    }
}
