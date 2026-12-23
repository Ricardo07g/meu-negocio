<?php

declare(strict_types=1);

namespace App\Modules\Seguranca\Configuracoes\Itens;

use App\Modules\Auditoria\Enums\DescricaoAtividade;
use App\Modules\Seguranca\Configuracoes\{AjusteDoItem, ItemComAjustes, ItemDeSeguranca};
use App\Modules\Seguranca\Enums\{MetodoDeConfirmacao, ModoExportacao, ParteDaConfirmacao, TipoAviso};
use App\Modules\Seguranca\Services\{AvisosDeSeguranca, PoliticaDeConfirmacao};
use App\Modules\Tenant\Models\Rede;
use LogicException;

/**
 * "Confirmacao de identidade" (ADR-0038, antes o 2FA para exportar do ADR-0030 — a chave publicada
 * continua `dois_fatores_exportar`). Ligado = `redes.confirmacao_ligada`; as escolhas moram nas
 * colunas `confirmacao_*` e sobrevivem a desligar e ligar. Quem le e a `PoliticaDeConfirmacao`.
 */
final class ConfirmacaoDaRede implements ItemComAjustes, ItemDeSeguranca
{
    public const PARTES = 'partes';

    public const METODO = 'metodo';

    /** Marca da linha da trilha cuja escolha deixou de pedir o codigo do app (ponto de atencao). */
    public const DEIXOU_DE_PEDIR_O_CODIGO = 'deixou_de_pedir_o_codigo';

    public const MINUTOS = 'minutos';

    public const EXPORTACAO = 'exportacao';

    private const MSG_CADA_ARQUIVO = 'Um código a cada arquivo só vale com “Só o código do app” e Exportações marcada.';

    /** @var array<string, array{explicacao: string, efeito: string, efeitoAoDesmarcar: string}> */
    private const PARTES_TEXTOS = [
        'exportacoes' => [
            'explicacao' => 'Extrato de conta e relatórios da auditoria.',
            'efeito' => 'Exportar o extrato e os relatórios da auditoria passa a pedir a confirmação.',
            'efeitoAoDesmarcar' => 'Exportar deixa de pedir a confirmação.',
        ],
        'contas_admin' => [
            'explicacao' => 'Criar, editar, inativar ou excluir um Admin, e dar ou tirar o perfil Admin.',
            'efeito' => 'Mexer em contas de Admin passa a pedir a confirmação ao salvar.',
            'efeitoAoDesmarcar' => 'Mexer em contas de Admin deixa de pedir a confirmação.',
        ],
        'usuarios' => [
            'explicacao' => 'Criar, editar, inativar, reativar ou excluir os demais usuários, e redefinir o 2FA deles.',
            'efeito' => 'Salvar, inativar ou excluir usuários passa a pedir a confirmação.',
            'efeitoAoDesmarcar' => 'Mexer nos usuários deixa de pedir a confirmação.',
        ],
        'perfis' => [
            'explicacao' => 'Criar, editar e excluir perfis de acesso.',
            'efeito' => 'Salvar ou excluir perfis de acesso passa a pedir a confirmação.',
            'efeitoAoDesmarcar' => 'Mexer nos perfis de acesso deixa de pedir a confirmação.',
        ],
        'descontos' => [
            'explicacao' => 'Aprovar o desconto que alguém da equipe pediu.',
            'efeito' => 'Aprovar um desconto passa a pedir a confirmação.',
            'efeitoAoDesmarcar' => 'Aprovar um desconto deixa de pedir a confirmação.',
        ],
    ];

    public function __construct(private readonly AvisosDeSeguranca $avisos) {}

    public function chave(): string
    {
        return 'dois_fatores_exportar';
    }

    public function nome(): string
    {
        return 'Confirmação de identidade';
    }

    public function descricao(): string
    {
        return 'Antes de ações sensíveis, pede a senha ou o código do celular de quem está salvando. Você escolhe onde e como.';
    }

    public function icone(): string
    {
        return 'feather-user-check';
    }

    public function peso(): int
    {
        return 20;
    }

    public function sempreAtivo(): bool
    {
        return false;
    }

    /** Os tres estados, para o (i). */
    public function oQueMuda(): array
    {
        return [
            'Desligado: o sistema não pede confirmação nas ações do dia a dia. Continua pedindo para trocar o e-mail, para aprovar computador e quando o anti-robô desconfia de algo.',
            'Ligado: nas partes marcadas, quem salva confirma que é ela — com o código do celular (vale o tempo escolhido) ou com a senha (vale 5 minutos).',
            'Com “Só o código do app”: quem não tem a verificação em duas etapas não faz essas ações até configurar no Meu Perfil.',
        ];
    }

    /** A janela de LIGAR: as escolhas gravadas (os padroes, na primeira vez). */
    public function oQueMudaAoLigar(Rede $rede): array
    {
        $partes = array_map(fn (ParteDaConfirmacao $parte): string => $parte->rotulo(), $this->partesMarcadas($rede));
        $metodo = MetodoDeConfirmacao::tryFrom((string) $rede->confirmacao_metodo) ?? MetodoDeConfirmacao::SenhaOuCodigo;

        return [
            'Pede a confirmação em: '.$this->emLista($partes).'.',
            $metodo === MetodoDeConfirmacao::SoCodigo ? 'Aceita só o código do app.' : 'Aceita a senha ou o código do app.',
            sprintf('O código vale por %s; a senha, por 5 minutos.', $this->rotuloDosMinutos((int) $rede->confirmacao_minutos)),
            'Dá para mudar essas escolhas logo abaixo do item.',
        ];
    }

    public function semIsso(): string
    {
        return 'Quem pegar um computador aberto ou a senha de alguém exporta dados e mexe em contas e perfis sem confirmar nada.';
    }

    public function comoFunciona(): string
    {
        return 'A confirmação é pedida ao salvar, numa janela sobre o formulário: nada do que foi digitado se perde. Abrir telas nunca pede.';
    }

    public function ativo(Rede $rede): bool
    {
        return (bool) $rede->confirmacao_ligada;
    }

    public function definir(Rede $rede, bool $ativo): void
    {
        if ($this->sempreAtivo()) {
            throw new LogicException('Item sempre ativo não pode ser alterado.');
        }

        if ((bool) $rede->confirmacao_ligada === $ativo) {
            return;
        }

        // Fora do $fillable da Rede de proposito: politica de seguranca nao entra por mass-assignment.
        $rede->forceFill(['confirmacao_ligada' => $ativo])->save();

        $linha = activity('acessos')->performedOn($rede)->causedBy(auth()->user());
        if ($ativo) {
            $linha->withProperties([
                'partes' => $this->valoresDasPartes($rede),
                'metodo' => (string) $rede->confirmacao_metodo,
                'minutos' => (int) $rede->confirmacao_minutos,
            ]);
        }
        $linha->log(($ativo ? DescricaoAtividade::ConfirmacaoDaRedeLigada : DescricaoAtividade::ConfirmacaoDaRedeDesligada)->value);

        $this->avisar($rede);
    }

    // ── Escolhas ───────────────────────────────────────────────────────────

    public function ajustes(Rede $rede): array
    {
        $metodo = MetodoDeConfirmacao::tryFrom((string) $rede->confirmacao_metodo) ?? MetodoDeConfirmacao::SenhaOuCodigo;
        $cadaArquivoVale = $this->cadaArquivoVale($rede, $metodo, $this->valoresDasPartes($rede));
        $voltaParaOTempo = $rede->confirmacao_exportacao_modo === ModoExportacao::CadaDownload
            ? ' “Um código a cada arquivo” volta para “Uma confirmação vale pelo tempo escolhido”.'
            : '';

        $partes = [];
        foreach (ParteDaConfirmacao::cases() as $parte) {
            $texto = self::PARTES_TEXTOS[$parte->value];
            $partes[$parte->value] = [
                'rotulo' => $parte->rotulo(),
                'explicacao' => $texto['explicacao'],
                'pergunta' => sprintf('Pedir a confirmação em %s?', $parte->rotulo()),
                'efeito' => $texto['efeito'],
                'perguntaAoDesmarcar' => sprintf('Deixar de pedir a confirmação em %s?', $parte->rotulo()),
                'efeitoAoDesmarcar' => $texto['efeitoAoDesmarcar'].($parte === ParteDaConfirmacao::Exportacoes ? $voltaParaOTempo : ''),
            ];
        }

        $minutos = [];
        foreach (PoliticaDeConfirmacao::VALIDADES as $valor) {
            $minutos[(string) $valor] = [
                'rotulo' => $this->rotuloDosMinutos($valor),
                'explicacao' => '',
                'pergunta' => sprintf('O código vale por %s?', $this->rotuloDosMinutos($valor)),
                'efeito' => sprintf('Depois do código, a pessoa não é perguntada de novo por %s neste navegador. A senha continua valendo 5 minutos.', $this->rotuloDosMinutos($valor)),
            ];
        }

        return [
            new AjusteDoItem(self::PARTES, 'Onde pedir', AjusteDoItem::CAIXAS, $partes, $this->valoresDasPartes($rede)),
            new AjusteDoItem(self::METODO, 'Como confirmar', AjusteDoItem::OPCOES, [
                MetodoDeConfirmacao::SenhaOuCodigo->value => [
                    'rotulo' => MetodoDeConfirmacao::SenhaOuCodigo->rotulo(),
                    'explicacao' => 'Quem tem o código do celular usa o código; quem não tem, a senha (vale 5 minutos).',
                    'pergunta' => 'Aceitar a senha ou o código do app?',
                    'efeito' => 'Quem não tem a verificação em duas etapas confirma com a senha, que vale 5 minutos.'.$voltaParaOTempo,
                ],
                MetodoDeConfirmacao::SoCodigo->value => [
                    'rotulo' => MetodoDeConfirmacao::SoCodigo->rotulo(),
                    'explicacao' => 'Quem não tem a verificação em duas etapas não faz essas ações até configurar no Meu Perfil.',
                    'pergunta' => 'Aceitar só o código do app?',
                    'efeito' => 'Nas partes marcadas e para aprovar computador, só o código do celular confirma. Quem não tem a verificação em duas etapas é levado a configurar no Meu Perfil.',
                ],
            ], $metodo->value),
            new AjusteDoItem(
                self::MINUTOS, 'Quanto tempo o código vale', AjusteDoItem::OPCOES, $minutos,
                (string) $this->minutosGravados($rede),
                ajuda: 'Quanto mais tempo, mais cômodo — e mais tempo para alguém usar um computador que ficou aberto. A senha vale sempre 5 minutos.',
                emLinha: true,
            ),
            new AjusteDoItem(self::EXPORTACAO, 'Exportações', AjusteDoItem::OPCOES, [
                ModoExportacao::Janela->value => [
                    'rotulo' => 'Uma confirmação vale pelo tempo escolhido',
                    'explicacao' => 'Depois de confirmar, a pessoa exporta à vontade enquanto a confirmação vale.',
                    'pergunta' => 'Uma confirmação vale pelo tempo escolhido?',
                    'efeito' => 'Depois de confirmar, a pessoa exporta à vontade pelo tempo escolhido neste navegador.',
                ],
                ModoExportacao::CadaDownload->value => [
                    'rotulo' => 'Um código a cada arquivo',
                    'explicacao' => 'Todo download pede o código de novo. Mais seguro e mais trabalhoso.',
                    'pergunta' => 'Pedir um código a cada arquivo?',
                    'efeito' => 'Cada download pede um código novo do aplicativo. No extrato, o código é pedido na hora de baixar o arquivo.',
                ],
            ], $rede->confirmacao_exportacao_modo->value,
                desabilitadas: $cadaArquivoVale ? [] : [ModoExportacao::CadaDownload->value],
                motivoDasDesabilitadas: $cadaArquivoVale ? null : self::MSG_CADA_ARQUIVO,
            ),
        ];
    }

    public function recusaDoAjuste(Rede $rede, string $ajuste, string|array $valor): ?string
    {
        return match ($ajuste) {
            self::PARTES => $this->recusaDasPartes($valor),
            self::METODO => is_string($valor) && MetodoDeConfirmacao::tryFrom($valor) !== null ? null : 'Escolha uma das formas de confirmar.',
            self::MINUTOS => is_string($valor) && in_array((int) $valor, PoliticaDeConfirmacao::VALIDADES, true) && ctype_digit($valor)
                ? null : 'Escolha 15 minutos, 30 minutos ou 1 hora.',
            self::EXPORTACAO => $this->recusaDaExportacao($rede, $valor),
            default => throw new LogicException("Escolha desconhecida: {$ajuste}"),
        };
    }

    public function definirAjuste(Rede $rede, string $ajuste, string|array $valor): bool
    {
        $antes = $this->valorGravado($rede, $ajuste);
        $depois = $ajuste === self::PARTES ? $this->emOrdem((array) $valor) : ($ajuste === self::MINUTOS ? (int) $valor : $valor);

        if ($antes === $depois) {
            return false;
        }

        $rede->forceFill(match ($ajuste) {
            self::PARTES => array_combine(
                array_map(fn (ParteDaConfirmacao $p): string => $p->coluna(), ParteDaConfirmacao::cases()),
                array_map(fn (ParteDaConfirmacao $p): bool => in_array($p->value, (array) $depois, true), ParteDaConfirmacao::cases()),
            ),
            self::METODO => ['confirmacao_metodo' => $depois],
            self::MINUTOS => ['confirmacao_minutos' => $depois],
            self::EXPORTACAO => ['confirmacao_exportacao_modo' => $depois],
            default => throw new LogicException("Escolha desconhecida: {$ajuste}"),
        })->save();
        $this->registrar($rede, $ajuste, $antes, $depois);

        // "Um codigo a cada arquivo" so vale com "so o codigo" e Exportacoes marcada: a escolha que
        // tira uma das duas volta a exportacao para "uma confirmacao vale pelo tempo" (aviso na janela).
        $metodo = MetodoDeConfirmacao::tryFrom((string) $rede->confirmacao_metodo) ?? MetodoDeConfirmacao::SenhaOuCodigo;
        if ($rede->confirmacao_exportacao_modo === ModoExportacao::CadaDownload
            && ! $this->cadaArquivoVale($rede, $metodo, $this->valoresDasPartes($rede))) {
            $rede->forceFill(['confirmacao_exportacao_modo' => ModoExportacao::Janela])->save();
            $this->registrar($rede, self::EXPORTACAO, ModoExportacao::CadaDownload->value, ModoExportacao::Janela->value);
        }

        $this->avisar($rede);

        return true;
    }

    public function confirmacaoDoAjuste(string $ajuste): string
    {
        return 'Confirmação de identidade atualizada.';
    }

    public function recusaDoItemDesligado(): string
    {
        return 'Ligue a confirmação de identidade antes de mudar as escolhas.';
    }

    public function avisoDosAjustesDesligados(): string
    {
        return 'Ligue o item para escolher onde e como pedir.';
    }

    private function rotuloDosMinutos(int $minutos): string
    {
        return PoliticaDeConfirmacao::rotuloDosMinutos($minutos);
    }

    // ── Apoio ──────────────────────────────────────────────────────────────

    /** @return list<ParteDaConfirmacao> */
    private function partesMarcadas(Rede $rede): array
    {
        return array_values(array_filter(ParteDaConfirmacao::cases(), fn (ParteDaConfirmacao $p): bool => (bool) $rede->getAttribute($p->coluna())));
    }

    /** @return list<string> */
    private function valoresDasPartes(Rede $rede): array
    {
        return array_map(fn (ParteDaConfirmacao $p): string => $p->value, $this->partesMarcadas($rede));
    }

    /**
     * @param  array<mixed>  $valores
     * @return list<string> na ordem do catalogo, sem repetir
     */
    private function emOrdem(array $valores): array
    {
        return array_values(array_filter(
            array_map(fn (ParteDaConfirmacao $p): string => $p->value, ParteDaConfirmacao::cases()),
            fn (string $parte): bool => in_array($parte, $valores, true),
        ));
    }

    private function minutosGravados(Rede $rede): int
    {
        $minutos = (int) $rede->confirmacao_minutos;

        return in_array($minutos, PoliticaDeConfirmacao::VALIDADES, true) ? $minutos : PoliticaDeConfirmacao::MINUTOS_PADRAO;
    }

    /** @return string|int|list<string> */
    private function valorGravado(Rede $rede, string $ajuste): string|int|array
    {
        return match ($ajuste) {
            self::PARTES => $this->valoresDasPartes($rede),
            self::METODO => (string) $rede->confirmacao_metodo,
            self::MINUTOS => (int) $rede->confirmacao_minutos,
            self::EXPORTACAO => $rede->confirmacao_exportacao_modo->value,
            default => throw new LogicException("Escolha desconhecida: {$ajuste}"),
        };
    }

    /** @param  list<string>  $partes */
    private function cadaArquivoVale(Rede $rede, MetodoDeConfirmacao $metodo, array $partes): bool
    {
        return $metodo === MetodoDeConfirmacao::SoCodigo && in_array(ParteDaConfirmacao::Exportacoes->value, $partes, true);
    }

    /** @param  string|list<string>  $valor */
    private function recusaDasPartes(string|array $valor): ?string
    {
        if (! is_array($valor) || $valor === []) {
            return 'Marque pelo menos uma parte. Para não pedir em nenhuma, desligue o item.';
        }

        foreach ($valor as $parte) {
            if (ParteDaConfirmacao::tryFrom($parte) === null) {
                return 'Escolha as partes da lista.';
            }
        }

        return null;
    }

    /** @param  string|list<string>  $valor */
    private function recusaDaExportacao(Rede $rede, string|array $valor): ?string
    {
        $modo = is_string($valor) ? ModoExportacao::tryFrom($valor) : null;

        if ($modo === null) {
            return 'Escolha uma das opções da exportação.';
        }

        $metodo = MetodoDeConfirmacao::tryFrom((string) $rede->confirmacao_metodo) ?? MetodoDeConfirmacao::SenhaOuCodigo;

        return $modo === ModoExportacao::CadaDownload && ! $this->cadaArquivoVale($rede, $metodo, $this->valoresDasPartes($rede))
            ? self::MSG_CADA_ARQUIVO
            : null;
    }

    /** @param  string|int|list<string>  $antes @param  string|int|list<string>  $depois */
    private function registrar(Rede $rede, string $ajuste, string|int|array $antes, string|int|array $depois): void
    {
        $propriedades = ['ajuste' => $ajuste, 'de' => $antes, 'para' => $depois];

        // A escolha que deixa de pedir o codigo do app em alguma parte e ponto de atencao da
        // auditoria, como desligar o 2FA (TipoPontoDeAtencao::DoisFatoresDesligado).
        if ($this->deixouDePedirOCodigo($rede, $ajuste, $antes, $depois)) {
            $propriedades[self::DEIXOU_DE_PEDIR_O_CODIGO] = true;
        }

        activity('acessos')
            ->performedOn($rede)
            ->causedBy(auth()->user())
            ->withProperties($propriedades)
            ->log(DescricaoAtividade::AjusteDaConfirmacaoAlterado->value);
    }

    /**
     * "So o codigo" trocado por "senha ou codigo" (a senha volta a valer), ou uma parte desmarcada
     * enquanto o metodo e "so o codigo" (ela deixa de pedir o codigo). Marcar parte, mudar a
     * validade ou o modo da exportacao nao tiram o codigo de lugar nenhum.
     *
     * @param  string|int|list<string>  $antes  @param  string|int|list<string>  $depois
     */
    private function deixouDePedirOCodigo(Rede $rede, string $ajuste, string|int|array $antes, string|int|array $depois): bool
    {
        $soCodigo = MetodoDeConfirmacao::SoCodigo->value;

        return match ($ajuste) {
            self::METODO => $antes === $soCodigo && $depois !== $soCodigo,
            self::PARTES => (string) $rede->confirmacao_metodo === $soCodigo && array_diff((array) $antes, (array) $depois) !== [],
            default => false,
        };
    }

    private function avisar(Rede $rede): void
    {
        $this->avisos->avisarAdminsDaRede(
            (int) $rede->getKey(),
            TipoAviso::ConfirmacaoDaRedeAlterada,
            excetoUsuarioId: auth()->id() ? (int) auth()->id() : null,
        );
    }

    /** @param  list<string>  $itens */
    private function emLista(array $itens): string
    {
        if (count($itens) <= 1) {
            return $itens[0] ?? '';
        }

        $ultimo = array_pop($itens);

        return implode(', ', $itens).' e '.$ultimo;
    }
}
