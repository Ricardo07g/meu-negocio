<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cabecalhos de seguranca HTTP e Content-Security-Policy (ADR-0023)
|--------------------------------------------------------------------------
|
| Aplicados pelo middleware App\Http\Middleware\CabecalhosSeguranca em toda
| resposta do Laravel. A politica e montada por App\Support\PoliticaCsp.
|
*/

/*
 | Limites padrao do volume por balde ("suave,duro,janela_segundos"): valem sem a variavel e
 | tambem quando ela vem malformada (App\Modules\Seguranca\Support\LimitesDeVolume).
 */
$volumePadrao = [
    'clientes' => '150,500,600',
    'exportacoes' => '10,30,3600',
    'usuarios' => '60,200,600',
];

return [

    'csp' => [

        /*
         | ativo     -> Content-Security-Policy: o navegador bloqueia o que violar.
         | relatorio -> Content-Security-Policy-Report-Only: so avisa no console.
         |              Use no primeiro deploy de uma mudanca de politica, para
         |              ver o que quebraria antes de quebrar.
         | desligado -> sem CSP (os demais cabecalhos continuam).
         */
        'modo' => env('CSP_MODO', 'ativo'),

        /*
         | Origens externas por diretiva, ALEM de 'self'. Servico novo no navegador
         | (widget, CDN, API chamada por fetch) entra aqui — sem isso, o navegador
         | bloqueia. As origens de arquivo (R2/storage) e do Vite em dev sao
         | resolvidas em runtime pela PoliticaCsp, nao listadas aqui.
         */
        'origens' => [
            // Turnstile (anti-bot do login/registro): script + o iframe do desafio.
            'script-src' => ['https://challenges.cloudflare.com'],
            'frame-src' => ['https://challenges.cloudflare.com'],

            // Google Fonts: a landing e o @import do theme.min.css do Duralux.
            'style-src' => ['https://fonts.googleapis.com'],
            'font-src' => ['https://fonts.gstatic.com'],

            // Autopreenchimento de endereco pelo CEP (layouts/app.blade.php).
            'connect-src' => ['https://viacep.com.br'],

            'img-src' => [],
        ],
    ],

    /*
     | Strict-Transport-Security, so em requisicao HTTPS. Sem includeSubDomains
     | nem preload: o dominio pai (up.railway.app) nao e nosso.
     */
    'hsts_max_age' => (int) env('HSTS_MAX_AGE', 31536000),

    /*
     | Canal de log dos eventos de seguranca (suspensao, confirmacao de identidade,
     | automacao...): o `seguranca` de config/logging.php, cujo destino sai do
     | LOG_SEGURANCA_CANAIS. Sem GUARDA_BOT_LOG_CANAL, os vereditos do pacote vao para
     | este mesmo canal (SegurancaServiceProvider). `?:`: variavel presente mas vazia
     | tambem cai no padrao (um canal "" nao existe).
     */
    'log_canal' => env('SEGURANCA_LOG_CANAL') ?: 'seguranca',

    /*
     | Teto dos avisos por e-mail: ate `teto` avisos por janela (por rede e por usuario);
     | o seguinte vira um unico resumo e o resto e retido ate a janela acabar.
     */
    'avisos' => [
        'teto' => 10,
        'janela_minutos' => 60,
    ],

    /*
     | Confirmacao de identidade ("confirme que e voce"): codigo do 2FA ou senha, com `tentativas`
     | erros por `decaimento_segundos`. Onde se pede, o metodo e a validade do codigo sao escolha da
     | rede (Seguranca > Configuracoes, ADR-0038); a senha vale 5 minutos. modo: ativo|desligado —
     | `desligado` solta so as excecoes por rota (trocar o e-mail e aprovar computador).
     */
    'confirmacao_identidade' => [
        'modo' => env('CONFIRMACAO_IDENTIDADE_MODO', 'ativo'),
        'tentativas' => 5,
        'decaimento_segundos' => 600,
    ],

    /*
     | Computador autorizado (ADR-0037): a rede liga o item nas Configuracoes; aqui ficam so a
     | chave de emergencia e os limites. `modo`: ativo|desligado — so `desligado` (normalizado)
     | desliga a barreira de TODAS as redes (defeito, provedor de e-mail fora do ar); valor
     | desconhecido vale `ativo`. `teto_emails_por_hora`: e-mails de pedido aos Admins por rede (no
     | dia em que o item e ligado, a equipe pede junto); acima, retidos — o sino continua mostrando.
     | `max_pendentes`: pedidos esperando por pessoa (o seguinte encerra o mais antigo).
     */
    'computador_autorizado' => [
        'modo' => env('COMPUTADOR_AUTORIZADO_MODO', 'ativo'),
        'teto_emails_por_hora' => 20,
        'max_pendentes' => 3,
    ],

    /*
     | Limites do GuardaBot (`guarda-bot.volume`) por balde: "suave,duro,janela_segundos", por
     | usuario. Acima do suave pede "confirme que e voce"; acima do duro recusa (e a politica do
     | app age). Lidos por routes/web.php ao registrar as rotas: com `route:cache`, mudar a
     | variavel pede um cache novo das rotas. Valor malformado (nao sao tres inteiros positivos
     | com duro >= suave) cai no padrao, com aviso no canal `seguranca`.
     */
    'volume' => [
        'clientes' => env('SEGURANCA_VOLUME_CLIENTES', $volumePadrao['clientes']),
        'exportacoes' => env('SEGURANCA_VOLUME_EXPORTACOES', $volumePadrao['exportacoes']),
        'usuarios' => env('SEGURANCA_VOLUME_USUARIOS', $volumePadrao['usuarios']),
    ],

    'volume_padrao' => $volumePadrao,

];
