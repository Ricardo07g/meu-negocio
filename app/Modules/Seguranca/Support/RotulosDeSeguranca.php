<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Support;

use App\Modules\Seguranca\Listeners\ResponderAAutomacao;
use Illuminate\Support\Str;

/**
 * Como o dono le, na trilha de auditoria, o vocabulario tecnico da seguranca: o motivo de
 * uma suspensao, o nivel de risco e os motivos do GuardaBot (os nomes da tabela
 * `guarda-bot.pesos`). So traduz NOMES — a trilha nunca guarda o dado bruto que gerou o
 * sinal (cabecalho, User-Agent, corpo). Nome desconhecido (detector novo) aparece
 * humanizado, nunca some.
 */
final class RotulosDeSeguranca
{
    private const MOTIVOS_DE_SUSPENSAO = [
        ResponderAAutomacao::MOTIVO_AUTOMACAO => 'Automação detectada na sessão',
        ResponderAAutomacao::MOTIVO_CONFIRMACAO_ESTOURADA => 'Tentativas de confirmar a identidade esgotadas',
    ];

    private const NIVEIS = [
        'baixo' => 'Baixo',
        'medio' => 'Médio',
        'alto' => 'Alto',
    ];

    private const MOTIVOS_DE_AUTOMACAO = [
        'automacao_declarada' => 'Ferramenta de automação declarada',
        'agente_ia_declarado' => 'Agente de IA declarado',
        'crawler' => 'Robô conhecido',
        'sem_user_agent' => 'Navegador sem identificação',
        'sem_accept_language' => 'Sem idioma do navegador',
        'sem_sec_fetch' => 'Sem os cabeçalhos de navegação',
        'client_hint_headless' => 'Navegador sem janela (headless)',
        'armadilha_preenchida' => 'Campo invisível preenchido',
        'armadilha_ausente' => 'Proteção do formulário ausente',
        'armadilha_invalida' => 'Proteção do formulário inválida',
        'envio_rapido' => 'Formulário enviado rápido demais',
        'carimbo_vencido' => 'Formulário vencido',
        'carimbo_de_outra_sessao' => 'Formulário de outra sessão',
        'sem_prova_js' => 'Sem a prova de JavaScript',
        'prova_js_invalida' => 'Prova de JavaScript inválida',
        'navegador_automatizado' => 'Navegador controlado por automação',
        'ambiente_incoerente' => 'Ambiente do navegador incoerente',
        'sem_interacao' => 'Sem interação de uma pessoa',
        'eventos_sinteticos' => 'Cliques ou teclas simulados',
        'volume_suave' => 'Acessos acima do normal',
        'volume_duro' => 'Acessos muito acima do limite',
    ];

    public static function motivoDeSuspensao(string $motivo): string
    {
        return self::MOTIVOS_DE_SUSPENSAO[$motivo] ?? self::humanizar($motivo);
    }

    public static function nivel(string $nivel): string
    {
        return self::NIVEIS[$nivel] ?? self::humanizar($nivel);
    }

    /**
     * @param  list<mixed>  $motivos  nomes gravados na trilha
     * @return list<string>
     */
    public static function motivosDeAutomacao(array $motivos): array
    {
        return array_values(array_map(
            fn (string $motivo): string => self::MOTIVOS_DE_AUTOMACAO[$motivo] ?? self::humanizar($motivo),
            array_filter($motivos, 'is_string'),
        ));
    }

    private static function humanizar(string $nome): string
    {
        return Str::ucfirst(trim(str_replace(['_', '-', '.'], ' ', $nome)));
    }
}
