<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Exceptions;

use RuntimeException;

/**
 * O 5o erro de codigo nas Configuracoes bloqueou a conta (BloqueioDeConta ja aplicado). O
 * controller encerra a sessao e responde 401 com a mensagem do bloqueio.
 */
class ContaBloqueadaNasConfiguracoes extends RuntimeException {}
