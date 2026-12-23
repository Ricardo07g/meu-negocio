<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use App\Enums\FormatoExportacao;
use App\Modules\Auditoria\DTOs\Mudanca;
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, ModuloAuditoria, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Support\RegistroDeAcessos;
use App\Modules\Conta\Models\Conta;
use App\Modules\Seguranca\Enums\{FormaDeAprovacao, MetodoDeConfirmacao, ModoExportacao, MotivoTrocaDeSenha, OrigemDoBloqueio, ParteDaConfirmacao, QuandoTrocarSenha};
use App\Modules\Seguranca\Services\PoliticaDeConfirmacao;
use App\Modules\Seguranca\Support\RotulosDeSeguranca;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Support\Percentual;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Frases dos registros manuais (acessos, 2FA, seguranca, caixa reaberto, perfis, exportacoes),
 * reconhecidos pela DescricaoAtividade — a mesma constante que quem grava usa. O detalhe
 * vem das propriedades que cada registro guarda.
 */
final class FrasesManuais
{
    /**
     * Registros que a frase cita alem do afetado (para a busca em lote).
     *
     * @return array<class-string<Model>, mixed>
     */
    public function citados(Atividade $atividade): array
    {
        return match (DescricaoAtividade::tryFrom((string) $atividade->description)) {
            DescricaoAtividade::ExportouExtrato, DescricaoAtividade::BaixouExtrato => [Conta::class => $this->propriedades($atividade)['conta_id'] ?? null],
            DescricaoAtividade::ExportouAuditoria => [
                Usuario::class => $this->filtrosExportados($atividade)['pessoa'] ?? null,
                Empresa::class => $this->filtrosExportados($atividade)['unidade'] ?? null,
            ],
            default => [],
        };
    }

    /** @return array{0: string, 1: list<Mudanca>} [frase, mudancas] */
    public function narrar(DescricaoAtividade $descricao, string $quem, Atividade $atividade, Registro $registro, Referencias $referencias): array
    {
        $p = $this->propriedades($atividade);
        $alvo = $registro->texto('nome') ?? $registro->numero();

        return match ($descricao) {
            DescricaoAtividade::Entrou => $this->entrou($quem, $p),
            DescricaoAtividade::Saiu => ["{$quem} saiu do sistema", []],
            DescricaoAtividade::RedefiniuASenha => ["{$quem} redefiniu a senha", []],
            DescricaoAtividade::ConfirmouOEmail => ["{$quem} confirmou o e-mail", []],
            DescricaoAtividade::AlterouAPropriaSenha => [
                "{$quem} alterou a própria senha",
                $this->so('Motivo', MotivoTrocaDeSenha::tryFrom((string) ($p['motivo'] ?? ''))?->rotulo()),
            ],
            DescricaoAtividade::SenhaRedefinidaPorOutraPessoa => ["{$quem} redefiniu a senha {$this->de($alvo)}", []],
            DescricaoAtividade::SenhaIncorreta => ["Tentativa de entrada com senha incorreta na conta {$this->de($alvo)}", []],
            DescricaoAtividade::ContaInativa => ["Tentativa de entrada na conta desativada {$this->de($alvo)}", []],
            DescricaoAtividade::CodigoIncorreto => ["Tentativa de entrada com código de verificação incorreto na conta {$this->de($alvo)}", []],
            DescricaoAtividade::DoisFatoresAtivado => ["{$quem} ativou a verificação em duas etapas", []],
            DescricaoAtividade::DoisFatoresDesativado => ["{$quem} desativou a verificação em duas etapas", []],
            DescricaoAtividade::DoisFatoresRedefinidoPeloAdministrador => ["{$quem} redefiniu a verificação em duas etapas {$this->de($alvo)}", []],
            DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte => [
                "{$quem} redefiniu a verificação em duas etapas {$this->de($alvo)}",
                $this->so('Motivo', $p['motivo'] ?? null),
            ],
            DescricaoAtividade::CodigoDeRecuperacaoUsado => ["{$quem} entrou com um código de recuperação", []],
            DescricaoAtividade::CodigosDeRecuperacaoRegenerados => ["{$quem} gerou novos códigos de recuperação", []],
            DescricaoAtividade::RedePassouAExigirDoisFatores => ["{$quem} passou a exigir verificação em duas etapas na rede", []],
            DescricaoAtividade::RedeDeixouDeExigirDoisFatores => ["{$quem} deixou de exigir verificação em duas etapas na rede", []],
            DescricaoAtividade::RedePassouAExigirDoisFatoresParaExportar => ["{$quem} ligou a exigência de verificação em duas etapas para exportar", []],
            DescricaoAtividade::RedeDeixouDeExigirDoisFatoresParaExportar => ["{$quem} desligou a exigência de verificação em duas etapas para exportar", []],
            DescricaoAtividade::ModoDaExportacaoAlterado => [
                "{$quem} mudou como o código é pedido para exportar",
                array_merge(
                    $this->so('De', ModoExportacao::tryFrom((string) ($p['de'] ?? ''))?->rotulo()),
                    $this->so('Para', ModoExportacao::tryFrom((string) ($p['para'] ?? ''))?->rotulo()),
                ),
            ],
            DescricaoAtividade::ConfirmacaoDaRedeLigada => [
                "{$quem} ligou a confirmação de identidade",
                array_merge(
                    $this->so('Onde', $this->valorDaConfirmacao('partes', $p['partes'] ?? null)),
                    $this->so('Como', $this->valorDaConfirmacao('metodo', $p['metodo'] ?? null)),
                    $this->so('Validade do código', $this->valorDaConfirmacao('minutos', $p['minutos'] ?? null)),
                ),
            ],
            DescricaoAtividade::ConfirmacaoDaRedeDesligada => ["{$quem} desligou a confirmação de identidade", []],
            DescricaoAtividade::AjusteDaConfirmacaoAlterado => [
                "{$quem} mudou a confirmação de identidade",
                array_merge(
                    $this->so('Escolha', self::ESCOLHAS_DA_CONFIRMACAO[(string) ($p['ajuste'] ?? '')] ?? null),
                    $this->so('De', $this->valorDaConfirmacao((string) ($p['ajuste'] ?? ''), $p['de'] ?? null)),
                    $this->so('Para', $this->valorDaConfirmacao((string) ($p['ajuste'] ?? ''), $p['para'] ?? null)),
                ),
            ],
            DescricaoAtividade::RedePassouAExigirTrocaDeSenhaPeriodica => [
                "{$quem} ligou a troca de senha periódica",
                $this->so('Período', $this->dias($p['dias'] ?? null)),
            ],
            DescricaoAtividade::RedeDeixouDeExigirTrocaDeSenhaPeriodica => ["{$quem} desligou a troca de senha periódica", []],
            DescricaoAtividade::PeriodoDaTrocaDeSenhaAlterado => [
                "{$quem} mudou o período da troca de senha",
                array_merge($this->so('De', $this->dias($p['de'] ?? null)), $this->so('Para', $this->dias($p['para'] ?? null))),
            ],
            DescricaoAtividade::PediuTrocaDeSenhaDaEquipe => [
                "{$quem} pediu a troca de senha de toda a equipe",
                $this->so('Quando', $this->quandoDaTroca($p)),
            ],
            DescricaoAtividade::PediuAutorizacaoDeComputador => [
                "{$quem} pediu autorização para usar um computador novo",
                $this->computador($p),
            ],
            DescricaoAtividade::AutorizouComputador => [
                ($p['forma'] ?? null) === FormaDeAprovacao::Email->value
                    ? "{$quem} autorizou o próprio computador pelo link do e-mail"
                    : "{$quem} autorizou um computador {$this->de($alvo)}",
                array_merge(
                    $this->computador($p),
                    $this->so('Aprovado', FormaDeAprovacao::tryFrom((string) ($p['forma'] ?? ''))?->rotulo()),
                    $this->so('Vale até', $this->diaLocal($p['vale_ate'] ?? null)),
                ),
            ],
            DescricaoAtividade::RecusouComputador => ["{$quem} recusou um computador {$this->de($alvo)}", $this->computador($p)],
            DescricaoAtividade::RevogouComputador => ["{$quem} revogou um computador {$this->de($alvo)}", $this->computador($p)],
            DescricaoAtividade::RedePassouAExigirComputadorAutorizado => [
                "{$quem} ligou a exigência de computador autorizado",
                $this->so('Prazo', $this->meses($p['meses'] ?? null)),
            ],
            DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado => [
                "{$quem} desligou a exigência de computador autorizado",
                $this->so('Motivo', $p['motivo'] ?? null),
            ],
            DescricaoAtividade::PrazoDoComputadorAutorizadoAlterado => [
                "{$quem} mudou o prazo do computador autorizado",
                array_merge(
                    $this->so('De', $this->meses($p['de'] ?? null)),
                    $this->so('Para', $this->meses($p['para'] ?? null)),
                    $this->so('Autorizações canceladas', $p['canceladas'] ?? null),
                ),
            ],
            DescricaoAtividade::PediuAprovacaoDeDesconto => [
                "{$quem} pediu aprovação de {$this->desconto($p)} numa venda",
                array_merge($this->valoresDoDesconto($p), $this->so('Limite de quem vende', $this->percentual($p['limite'] ?? null)), $this->so('Motivo', $p['motivo'] ?? null)),
            ],
            DescricaoAtividade::CancelouPedidoDeDesconto => [
                "{$quem} cancelou o próprio pedido de desconto",
                array_merge($this->valoresDoDesconto($p), $this->so('Motivo', $p['motivo'] ?? null)),
            ],
            DescricaoAtividade::PedidoDeDescontoVenceu => [
                ($p['aprovado'] ?? false)
                    ? "A aprovação de desconto{$this->deQuemPediu($registro)} venceu sem ser usada"
                    : "O pedido de desconto{$this->deQuemPediu($registro)} venceu",
                $this->valoresDoDesconto($p),
            ],
            DescricaoAtividade::AprovouDesconto => ["{$quem} aprovou {$this->desconto($p)}{$this->deQuemPediu($registro, ' pedido por')}", $this->valoresDoDesconto($p)],
            DescricaoAtividade::RecusouDesconto => [
                "{$quem} recusou {$this->desconto($p)}{$this->deQuemPediu($registro, ' pedido por')}",
                array_merge($this->valoresDoDesconto($p), $this->so('Motivo', $p['motivo'] ?? null)),
            ],
            DescricaoAtividade::UsouAprovacaoDeDesconto => ["{$quem} registrou uma venda com {$this->desconto($p)} aprovado", $this->valoresDoDesconto($p)],
            DescricaoAtividade::CaixaReaberto => [
                trim("{$quem} reabriu o caixa ".(($data = $registro->texto('data')) !== null ? "de {$data}" : '')),
                $this->so('Motivo', $p['motivo'] ?? null),
            ],
            DescricaoAtividade::CriouPerfilDeAcesso, DescricaoAtividade::ExcluiuPerfilDeAcesso => $this->perfilCriadoOuExcluido($descricao, $quem, $p, $registro),
            DescricaoAtividade::AlterouPerfilDeAcesso => $this->perfilAlterado($quem, $p, $registro),
            DescricaoAtividade::AtribuiuPerfilAoUsuario => [
                "{$quem} criou o usuário '{$alvo}' com o perfil ".($this->texto($p['perfil']['depois'] ?? null) ?? '—'),
                [new Mudanca('Perfil', null, $this->texto($p['perfil']['depois'] ?? null))],
            ],
            DescricaoAtividade::AlterouPerfilDoUsuario => [
                "{$quem} trocou o perfil de '{$alvo}' de ".($this->texto($p['perfil']['antes'] ?? null) ?? '(nenhum)')
                    .' para '.($this->texto($p['perfil']['depois'] ?? null) ?? '(nenhum)'),
                [new Mudanca('Perfil', $this->texto($p['perfil']['antes'] ?? null), $this->texto($p['perfil']['depois'] ?? null))],
            ],
            DescricaoAtividade::InativouUsuario => ["{$quem} inativou a conta de '{$alvo}'", []],
            DescricaoAtividade::AtivouUsuario => ["{$quem} ativou de novo a conta de '{$alvo}'", []],
            DescricaoAtividade::ExportouExtrato => $this->extrato('exportou', $quem, $p, $referencias),
            DescricaoAtividade::BaixouExtrato => $this->extrato('baixou', $quem, $p, $referencias),
            DescricaoAtividade::ExportouAuditoria => $this->auditoria($quem, $p, $this->filtrosExportados($atividade), $referencias),
            DescricaoAtividade::AcaoNegada => [$this->acaoNegada($quem, $atividade, $registro, $p), []],
            DescricaoAtividade::ContaSuspensa => [
                "{$quem} suspendeu a conta {$this->de($alvo)} por segurança",
                $this->so('Motivo', is_string($p['motivo'] ?? null) ? RotulosDeSeguranca::motivoDeSuspensao($p['motivo']) : null),
            ],
            DescricaoAtividade::ContaReativada => ["{$quem} reativou a conta {$this->de($alvo)}", []],
            DescricaoAtividade::EntradaDeContaSuspensa => ["Tentativa de entrada na conta suspensa {$this->de($alvo)}", []],
            DescricaoAtividade::ContaBloqueadaPorErrosDeCodigo => [
                "Conta {$this->de($alvo)} bloqueada por 10 minutos por erros no código",
                $this->so('Onde', is_string($p['origem'] ?? null) ? OrigemDoBloqueio::tryFrom($p['origem'])?->rotulo() : null),
            ],
            DescricaoAtividade::IdentidadeConfirmada => ["{$quem} confirmou a identidade", []],
            DescricaoAtividade::IdentidadeRecusada => ["{$quem} errou o código ou a senha ao confirmar a identidade", []],
            DescricaoAtividade::AutomacaoDetectada => [
                "{$quem} detectou atividade automatizada na sessão {$this->de($alvo)}",
                [
                    ...$this->so('Nível de risco', is_string($p['nivel'] ?? null) ? RotulosDeSeguranca::nivel($p['nivel']) : null),
                    ...$this->so('Motivos', is_array($p['motivos'] ?? null) ? RotulosDeSeguranca::motivosDeAutomacao(array_values($p['motivos'])) : null),
                ],
            ],
        };
    }

    /** Verbo pelo sufixo do nome da rota; o que nao se reconhece vira "acessar". */
    private const VERBOS_DA_ROTA = [
        'index' => 'abrir', 'show' => 'ver', 'create' => 'criar', 'store' => 'criar',
        'edit' => 'editar', 'update' => 'alterar', 'destroy' => 'excluir',
        'aprovar' => 'aprovar', 'recusar' => 'recusar',
    ];

    /** Telas que se citam com artigo; as demais aparecem pelo nome da rota, humanizado. */
    private const TELAS = ['auditoria' => 'a auditoria', 'aprovacoes-desconto' => 'as aprovações de desconto'];

    /**
     * "Colega tentou excluir o produto 'X', sem permissao" / "tentou abrir a auditoria, sem permissao".
     *
     * @param  array<string, mixed>  $p
     */
    private function acaoNegada(string $quem, Atividade $atividade, Registro $registro, array $p): string
    {
        $rota = is_string($p['rota'] ?? null) ? $p['rota'] : '';
        $partes = $rota === '' ? [] : explode('.', $rota);
        $sufixo = $partes === [] ? '' : array_pop($partes);
        $verbo = self::VERBOS_DA_ROTA[$sufixo] ?? null;
        $legivel = trim(str_replace(['.', '_', '-'], ' ', $rota));

        if ($verbo === null) {
            $comRegistro = $atividade->subject_type !== null && is_numeric($atividade->subject_id)
                ? ' para '.$registro->alvo()
                : '';

            return trim("{$quem} tentou acessar a tela «{$legivel}»{$comRegistro}, sem permissão");
        }

        $recurso = $partes[0] ?? '';
        $alvo = match (true) {
            $atividade->subject_type !== null && is_numeric($atividade->subject_id) => $registro->alvo(),
            isset(self::TELAS[$recurso]) => self::TELAS[$recurso],
            default => trim(str_replace(['.', '_', '-'], ' ', implode('.', $partes))),
        };

        return trim("{$quem} tentou {$verbo} {$alvo}", ' ').', sem permissão';
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function entrou(string $quem, array $p): array
    {
        if (($p['via'] ?? null) === RegistroDeAcessos::VIA_LEMBRAR_ME) {
            return ["{$quem} voltou a entrar pelo 'manter conectado'", [new Mudanca('Forma de entrada', null, "Pelo 'manter conectado', sem digitar a senha")]];
        }

        $comDoisFatores = ($p['via'] ?? null) === 'senha+2fa';
        $mudancas = [new Mudanca('Forma de entrada', null, $comDoisFatores ? 'Senha e verificação em duas etapas' : 'Senha')];

        if (array_key_exists('lembrar_me', $p)) {
            $mudancas[] = new Mudanca('Manter conectado', null, $p['lembrar_me'] ? 'Sim' : 'Não');
        }

        return ["{$quem} entrou no sistema".($comDoisFatores ? ' com verificação em duas etapas' : ''), $mudancas];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function perfilCriadoOuExcluido(DescricaoAtividade $descricao, string $quem, array $p, Registro $registro): array
    {
        $nome = $this->texto($p['nome'] ?? null) ?? $registro->texto('name') ?? $registro->numero();
        $verbo = $descricao === DescricaoAtividade::CriouPerfilDeAcesso ? 'criou' : 'excluiu';
        $antes = $verbo === 'excluiu';
        $permissoes = $this->texto($p['permissoes'] ?? null);

        $mudancas = [new Mudanca('Nome', $antes ? $nome : null, $antes ? null : $nome)];
        if ($permissoes !== null) {
            $mudancas[] = new Mudanca('Permissões', $antes ? $permissoes : null, $antes ? null : $permissoes);
        }
        // Perfil novo nasce com 0%: so vale contar quando ja nasce com limite.
        if (! $antes && is_numeric($p['limite_desconto'] ?? null) && (float) $p['limite_desconto'] > 0) {
            $mudancas[] = new Mudanca('Limite de desconto', null, $this->percentual($p['limite_desconto']));
        }

        return ["{$quem} {$verbo} o perfil de acesso '{$nome}'", $mudancas];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function perfilAlterado(string $quem, array $p, Registro $registro): array
    {
        $nome = is_array($p['nome'] ?? null) ? $p['nome'] : null;
        $limite = is_array($p['limite_desconto'] ?? null) ? $p['limite_desconto'] : null;
        $atual = $this->texto($nome['depois'] ?? null) ?? $registro->texto('name') ?? $registro->numero();

        return ["{$quem} alterou o perfil de acesso '{$atual}'", array_values(array_filter([
            $nome !== null ? new Mudanca('Nome', $this->texto($nome['antes'] ?? null), $this->texto($nome['depois'] ?? null)) : null,
            $limite !== null ? new Mudanca('Limite de desconto', $this->percentual($limite['antes'] ?? null), $this->percentual($limite['depois'] ?? null)) : null,
            ...$this->so('Permissões adicionadas', $p['permissoes_adicionadas'] ?? null),
            ...$this->so('Permissões removidas', $p['permissoes_removidas'] ?? null),
        ]))];
    }

    /**
     * "8,7% de desconto".
     *
     * @param  array<string, mixed>  $p
     */
    private function desconto(array $p): string
    {
        $percentual = $this->percentual($p['percentual'] ?? null);

        return $percentual !== null ? "{$percentual} de desconto" : 'um desconto';
    }

    private function deQuemPediu(Registro $registro, string $ligacao = ' de'): string
    {
        $quem = $registro->texto('solicitante_id');

        return $quem !== null ? "{$ligacao} {$quem}" : '';
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<Mudanca>
     */
    private function valoresDoDesconto(array $p): array
    {
        $reais = fn (string $campo): ?string => is_numeric($p[$campo] ?? null) ? Formatador::dinheiro($p[$campo]) : null;

        return array_merge(
            $this->so('Preço de tabela', $reais('valor_tabela')),
            $this->so('Valor cobrado', $reais('valor_cobrado')),
        );
    }

    /** Limite de desconto do perfil: "10%", "7,5%", "0%". */
    private function percentual(mixed $valor): ?string
    {
        if (! is_numeric($valor)) {
            return null;
        }

        return Percentual::texto((float) $valor);
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function extrato(string $verbo, string $quem, array $p, Referencias $referencias): array
    {
        $contaId = is_numeric($p['conta_id'] ?? null) ? (int) $p['conta_id'] : null;
        $conta = $contaId !== null ? ($referencias->nome(Conta::class, $contaId) ?? "#{$contaId}") : null;
        $de = $this->texto($p['periodo_inicio'] ?? null);
        $ate = $this->texto($p['periodo_fim'] ?? null);
        $periodo = $de !== null && $ate !== null ? "{$de} a {$ate}" : null;
        $formato = $this->formato($p['formato'] ?? null);

        $frase = "{$quem} {$verbo} o extrato"
            .($conta !== null ? " da conta '{$conta}'" : '')
            .($periodo !== null ? " de {$periodo}" : '')
            .($formato !== null ? " em {$formato}" : '');

        return [$frase, array_values(array_filter([
            $conta !== null ? new Mudanca('Conta', null, $conta) : null,
            $periodo !== null ? new Mudanca('Período', null, $periodo) : null,
            $formato !== null ? new Mudanca('Formato', null, $formato) : null,
        ]))];
    }

    /**
     * "exportou a auditoria de 01/12/2026 a 05/12/2026 em CSV"; um dia so (o PDF, ou a planilha
     * de um dia) vira "do dia 05/12/2026". Os filtros vao no detalhe, com os nomes da rede.
     *
     * @param  array<string, mixed>  $p
     * @param  array<string, mixed>  $filtros
     * @return array{0: string, 1: list<Mudanca>}
     */
    private function auditoria(string $quem, array $p, array $filtros, Referencias $referencias): array
    {
        $de = $this->dia($p['de'] ?? null);
        $ate = $this->dia($p['ate'] ?? null);
        [$periodo, $naFrase] = match (true) {
            $de === null || $ate === null => [null, null],
            $de === $ate => [$de, "do dia {$de}"],
            default => ["{$de} a {$ate}", "de {$de} a {$ate}"],
        };
        $formato = $this->formato($p['formato'] ?? null);

        $nome = fn (string $classe, mixed $id): ?string => is_numeric($id)
            ? ($referencias->nome($classe, (int) $id) ?? '#'.(int) $id)
            : null;
        $recorte = array_filter([
            'Pessoa' => $nome(Usuario::class, $filtros['pessoa'] ?? null),
            'Unidade' => $nome(Empresa::class, $filtros['unidade'] ?? null),
            'Categoria' => CategoriaAuditoria::tryFrom((string) ($filtros['categoria'] ?? ''))?->label(),
            'Módulo' => ModuloAuditoria::tryFrom((string) ($filtros['modulo'] ?? ''))?->label(),
            'Ponto de atenção' => TipoPontoDeAtencao::tryFrom((string) ($filtros['ponto'] ?? ''))?->label(),
            'Atenção' => ! empty($filtros['atencao']) ? 'só os pontos de atenção' : null,
        ]);

        $frase = "{$quem} exportou a auditoria"
            .($naFrase !== null ? " {$naFrase}" : '')
            .($formato !== null ? " em {$formato}" : '');

        return [$frase, array_values(array_filter([
            $periodo !== null ? new Mudanca('Período', null, $periodo) : null,
            $formato !== null ? new Mudanca('Formato', null, $formato) : null,
            $recorte !== [] ? new Mudanca('Filtros', null, implode(' · ', array_map(
                fn (string $campo, string $valor): string => "{$campo}: {$valor}",
                array_keys($recorte),
                $recorte,
            ))) : null,
        ]))];
    }

    /** Rotulo do formato exportado: o da planilha ("CSV", "Excel (XLSX)") ou o proprio, em maiusculas ("PDF"). */
    private function formato(mixed $valor): ?string
    {
        $texto = $this->texto($valor);

        return $texto === null ? null : (FormatoExportacao::tryFrom($texto)?->label() ?? mb_strtoupper($texto));
    }

    /** `Y-m-d` gravado -> "05/12/2026"; o que nao for data fica como veio. */
    private function dia(mixed $valor): ?string
    {
        $texto = $this->texto($valor);

        if ($texto === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto) !== 1) {
            return $texto;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $texto)?->format('d/m/Y') ?? $texto;
    }

    /** @return array<string, mixed> os filtros gravados numa exportacao da auditoria */
    private function filtrosExportados(Atividade $atividade): array
    {
        $filtros = $this->propriedades($atividade)['filtros'] ?? null;

        return is_array($filtros) ? $filtros : [];
    }

    /** "de Joana", ou "#12" sem o "de" quando o nome nao e da rede. */
    private function de(string $alvo): string
    {
        return str_starts_with($alvo, '#') ? $alvo : "de {$alvo}";
    }

    /**
     * "Agora" ou "A partir de 22/12" (fuso da auditoria) para o pedido de troca de senha.
     *
     * @param  array<string, mixed>  $p
     */
    private function quandoDaTroca(array $p): ?string
    {
        if (($p['quando'] ?? null) === QuandoTrocarSenha::Agora->value) {
            return QuandoTrocarSenha::Agora->rotulo();
        }

        if (! is_string($p['vale_a_partir'] ?? null)) {
            return null;
        }

        try {
            return 'A partir de '.CarbonImmutable::parse($p['vale_a_partir'])->setTimezone((string) config('auditoria.fuso'))->format('d/m');
        } catch (\Throwable) {
            return null;
        }
    }

    /** "45 dias" a partir do numero gravado nas propriedades (ou null, se nao for um numero). */
    /** As escolhas do item "Confirmacao de identidade" (ADR-0038), como a tela as chama. */
    private const ESCOLHAS_DA_CONFIRMACAO = [
        'partes' => 'Onde pedir',
        'metodo' => 'Como confirmar',
        'minutos' => 'Quanto tempo o código vale',
        'exportacao' => 'Exportações',
    ];

    /** O valor gravado de uma escolha da confirmacao, como a tela o mostra (nunca o valor cru). */
    private function valorDaConfirmacao(string $ajuste, mixed $valor): ?string
    {
        return match ($ajuste) {
            'partes' => is_array($valor)
                ? implode(', ', array_filter(array_map(fn ($v) => ParteDaConfirmacao::tryFrom((string) $v)?->rotulo(), $valor))) ?: 'nenhuma'
                : null,
            'metodo' => MetodoDeConfirmacao::tryFrom((string) $valor)?->rotulo(),
            'minutos' => is_numeric($valor) ? PoliticaDeConfirmacao::rotuloDosMinutos((int) $valor) : null,
            'exportacao' => match (ModoExportacao::tryFrom((string) $valor)) {
                ModoExportacao::Janela => 'Uma confirmação vale pelo tempo escolhido',
                ModoExportacao::CadaDownload => 'Um código a cada arquivo',
                null => null,
            },
            default => null,
        };
    }

    private function dias(mixed $valor): ?string
    {
        return is_numeric($valor) ? ((int) $valor).' dias' : null;
    }

    /**
     * O computador de um pedido: o nome digitado e o rotulo do navegador (nunca o token).
     *
     * @param  array<string, mixed>  $p
     * @return list<Mudanca>
     */
    private function computador(array $p): array
    {
        return array_merge($this->so('Computador', $p['nome'] ?? null), $this->so('Navegador', $p['navegador'] ?? null));
    }

    /** O prazo do computador autorizado: 1 mes, N meses ou 1 ano. */
    private function meses(mixed $valor): ?string
    {
        if (! is_numeric($valor)) {
            return null;
        }

        return match ((int) $valor) {
            1 => '1 mês',
            12 => '1 ano',
            default => ((int) $valor).' meses',
        };
    }

    /** `Y-m-d` (dia local ja calculado por quem gravou) -> `d/m/Y`. */
    private function diaLocal(mixed $valor): ?string
    {
        if (! is_string($valor) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $valor)?->format('d/m/Y');
    }

    /** @return list<Mudanca> uma linha so, quando o valor existe */
    private function so(string $campo, mixed $valor): array
    {
        $texto = $this->texto($valor);

        return $texto !== null ? [new Mudanca($campo, null, $texto)] : [];
    }

    private function texto(mixed $valor): ?string
    {
        if (is_array($valor)) {
            $valor = implode(', ', array_filter($valor, 'is_scalar'));
        }

        return is_scalar($valor) && (string) $valor !== '' ? (string) $valor : null;
    }

    /** @return array<string, mixed> */
    private function propriedades(Atividade $atividade): array
    {
        return $atividade->properties instanceof Collection ? $atividade->properties->all() : [];
    }
}
