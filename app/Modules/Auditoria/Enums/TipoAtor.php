<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Enums;

/**
 * Quem agiu, em categoria: uma pessoa logada, o sistema (console, fila), o suporte (comando
 * de redefinicao do 2FA) ou alguem que nao se identificou (tentativa de entrada). A view
 * escolhe o icone por este valor, nunca pelo texto exibido.
 */
enum TipoAtor: string
{
    case Pessoa = 'pessoa';
    case Sistema = 'sistema';
    case Suporte = 'suporte';
    case NaoIdentificado = 'nao_identificado';

    /** @return array{0: string, 1: string} icone Feather e cor (sem iniciais: so a pessoa as tem) */
    public function aparencia(): array
    {
        return match ($this) {
            self::NaoIdentificado => ['feather-user-x', 'danger'],
            self::Suporte => ['feather-life-buoy', 'info'],
            self::Sistema => ['feather-cpu', 'secondary'],
            self::Pessoa => ['feather-user', 'primary'],
        };
    }
}
