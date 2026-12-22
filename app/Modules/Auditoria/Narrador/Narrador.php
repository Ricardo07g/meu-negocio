<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use App\Enums\StatusAgendamento;
use App\Modules\Agenda\Models\Agendamento;
use App\Modules\Auditoria\DTOs\{LinhaAuditoria, Mudanca, PontoDeAtencao};
use App\Modules\Auditoria\Enums\{CategoriaAuditoria, DescricaoAtividade, ModuloAuditoria, TipoAtor, TipoPontoDeAtencao};
use App\Modules\Auditoria\Models\Atividade;
use App\Modules\Auditoria\Narrador\Descritores\Generico;
use App\Modules\Pagamento\Models\Pagamento;
use App\Modules\Tenant\Models\Empresa;
use App\Modules\Usuario\Models\Usuario;
use App\Support\CamposForaDaTrilha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\{Collection, Str};

/**
 * Transforma as atividades da trilha em linhas que o dono le: "Maria registrou a venda #123
 * de Ana — R$ 150,00", "Tentativa de entrada com senha incorreta na conta de Joana".
 *
 * Para uma pagina inteira, numa quantidade fixa de consultas (uma por tipo de registro, nao
 * uma por linha): 1) os registros afetados; 2) os citados (referencias, unidades, quem fez);
 * 3) os pontos de atencao, com a MESMA regra SQL do resumo (TipoPontoDeAtencao). Tudo dentro
 * da rede informada — linha de outra rede e descartada, e id de outra rede vira "#id".
 *
 * Uma operacao (`batch_uuid`) vira uma linha principal com as demais como sub-itens. A
 * principal e, nesta ordem: a que muda o estado (cancelou, estornou, finalizou); a que cria,
 * exclui ou e um registro manual; a do model mais pesado (a venda vence a parcela); a ultima.
 * Uma operacao partida entre duas paginas do cursor aparece em cada uma com o que ela tem.
 */
final class Narrador
{
    /**
     * Nunca no detalhe: chaves, tenant (a unidade ja vem a parte) e tudo que nunca vai para a
     * trilha (carimbos e segredos — defesa em profundidade, se um dia chegarem as propriedades).
     */
    private const OCULTOS = ['id', 'rede_id', 'empresa_id', 'deleted_at', ...CamposForaDaTrilha::SEMPRE];

    private const EVENTOS = ['created', 'updated', 'deleted'];

    /** @var array<string, Descritor> */
    private array $descritores = [];

    public function __construct(private readonly FrasesManuais $manuais) {}

    /**
     * @param  iterable<Atividade>  $atividades  uma pagina da trilha, na ordem de exibicao
     * @param  bool  $juntar  junta as linhas do mesmo registro dentro de uma operacao (so na leitura;
     *                        a planilha passa `false` para ficar 1:1 com o banco)
     * @return Collection<int, LinhaAuditoria> uma por operacao, na ordem recebida
     */
    public function narrar(iterable $atividades, int $redeId, bool $juntar = true): Collection
    {
        /** @var Collection<int, Atividade> $lista */
        $lista = collect($atividades)
            ->filter(fn (Atividade $a): bool => (int) $a->rede_id === $redeId)
            ->values();

        if ($lista->isEmpty()) {
            return new Collection;
        }

        $referencias = new Referencias($redeId, fn (string $classe): Descritor => $this->descritorDaClasse($classe));
        $formatador = new Formatador($referencias, (string) config('auditoria.fuso'));

        $referencias->carregar($this->afetados($lista));
        $referencias->carregar($this->citados($lista, $referencias));
        $tipos = $this->tiposDeAtencao($lista->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(), $redeId);

        if ($juntar) {
            [$lista, $tipos] = $this->juntarDoMesmoRegistro($lista, $tipos);
        }

        $narradas = $lista->map(fn (Atividade $a): array => $this->narrarUma($a, $referencias, $formatador, $tipos[(int) $a->id] ?? []));

        return $this->agrupar($narradas);
    }

    /**
     * Lista longa (o PDF do dia), narrada em pedacos de cerca de `$tamanho` atividades: as
     * consultas em lote crescem com o pedaco, nao com a lista. Uma operacao nunca e partida
     * entre dois pedacos (passa do tamanho se precisar), entao o resultado e o mesmo de
     * `narrar()` com a lista inteira.
     *
     * @param  iterable<Atividade>  $atividades  na ordem de exibicao
     * @return Collection<int, LinhaAuditoria> uma por operacao, na ordem recebida
     */
    public function narrarEmPedacos(iterable $atividades, int $redeId, int $tamanho = 500): Collection
    {
        $pedacos = [];
        $atual = [];

        foreach (collect($atividades)->groupBy(fn (Atividade $a): string => self::operacaoDe($a)) as $operacao) {
            if ($atual !== [] && count($atual) + $operacao->count() > $tamanho) {
                $pedacos[] = $atual;
                $atual = [];
            }

            array_push($atual, ...$operacao->all());
        }

        if ($atual !== []) {
            $pedacos[] = $atual;
        }

        return collect($pedacos)
            ->flatMap(fn (array $pedaco): Collection => $this->narrar($pedaco, $redeId))
            ->values();
    }

    /**
     * Os pontos de atencao do resumo do dia, narrados: a frase da linha que representa cada
     * operacao e os tipos da operacao INTEIRA (um estorno e tambem cancelamento, mesmo que a
     * linha que o representa so tenha um dos dois). Mesma ordem recebida.
     *
     * @param  iterable<PontoDeAtencao>  $pontos
     * @return Collection<int, array{linha: LinhaAuditoria, tipos: list<TipoPontoDeAtencao>}>
     */
    public function narrarPontos(iterable $pontos, int $redeId): Collection
    {
        /** @var Collection<int, PontoDeAtencao> $pontos */
        $pontos = collect($pontos)->values();
        $linhas = $this->narrar($pontos->map(fn (PontoDeAtencao $ponto): Atividade => $ponto->atividade), $redeId)
            ->keyBy(fn (LinhaAuditoria $linha): int => $linha->id);

        return $pontos
            ->filter(fn (PontoDeAtencao $ponto): bool => $linhas->has((int) $ponto->atividade->id))
            ->map(fn (PontoDeAtencao $ponto): array => [
                'linha' => $linhas[(int) $ponto->atividade->id],
                'tipos' => $ponto->tipos,
            ])
            ->values();
    }

    /** O descritor do tipo gravado em `subject_type` (o generico quando nao ha um proprio). */
    public function descritorDe(?string $tipo): Descritor
    {
        if ($tipo === null || $tipo === '') {
            return new Generico;
        }

        return $this->descritorDaClasse(Relation::getMorphedModel($tipo) ?? $tipo);
    }

    private function descritorDaClasse(string $classe): Descritor
    {
        if (! isset($this->descritores[$classe])) {
            $nome = __NAMESPACE__.'\\Descritores\\'.class_basename($classe);
            $descritor = class_exists($nome) && is_subclass_of($nome, Descritor::class) ? new $nome : null;

            $this->descritores[$classe] = $descritor !== null && $descritor->modelo() === $classe
                ? $descritor
                : new Generico(is_subclass_of($classe, Model::class) ? $classe : null);
        }

        return $this->descritores[$classe];
    }

    // ── Busca em lote ─────────────────────────────────────────────────────

    /**
     * @param  Collection<int, Atividade>  $lista
     * @return array<class-string<Model>, list<int>>
     */
    private function afetados(Collection $lista): array
    {
        $pedidos = [];

        foreach ($lista as $atividade) {
            if (is_numeric($atividade->subject_id)) {
                $pedidos[$this->descritorDe($atividade->subject_type)->modelo()][] = (int) $atividade->subject_id;
            }
        }

        return $pedidos;
    }

    /**
     * Registros citados: campos de referencia (no estado atual, antes e depois), a unidade,
     * quem fez e a conta das exportacoes. So os que tem nome a mostrar.
     *
     * @param  Collection<int, Atividade>  $lista
     * @return array<class-string<Model>, list<int>>
     */
    private function citados(Collection $lista, Referencias $referencias): array
    {
        $pedidos = [];
        $pedir = function (string $classe, mixed $id) use (&$pedidos): void {
            if (is_numeric($id) && (int) $id > 0 && $this->descritorDaClasse($classe)->campoNome() !== null) {
                $pedidos[$classe][] = (int) $id;
            }
        };

        foreach ($lista as $atividade) {
            $descritor = $this->descritorDe($atividade->subject_type);
            [$novos, $antigos] = $this->diff($atividade);
            $atual = is_numeric($atividade->subject_id)
                ? ($referencias->registro($descritor->modelo(), (int) $atividade->subject_id) ?? [])
                : [];

            foreach ($descritor->referencias() as $campo => $classe) {
                foreach ([$atual, $antigos, $novos] as $estado) {
                    $pedir($classe, $estado[$campo] ?? null);
                }
            }

            $pedir(Empresa::class, $atividade->empresa_id);

            // So linha antiga, sem a foto do nome de quem fez, precisa do nome atual.
            if ($this->causadoPorUsuario($atividade) && ! $atividade->causer_nome) {
                $pedir(Usuario::class, $atividade->causer_id);
            }

            foreach ($this->manuais->citados($atividade) as $classe => $id) {
                $pedir($classe, $id);
            }
        }

        return $pedidos;
    }

    /**
     * Tipos de ponto de atencao de cada atividade da pagina, numa consulta so, pela mesma
     * regra SQL do resumo do dia.
     *
     * @param  list<int>  $ids
     * @return array<int, list<TipoPontoDeAtencao>>
     */
    private function tiposDeAtencao(array $ids, int $redeId): array
    {
        $partes = array_map(
            fn (TipoPontoDeAtencao $tipo) => Atividade::query()
                ->where('rede_id', $redeId)
                ->whereIn('id', $ids)
                ->where(fn (Builder $q) => $tipo->restringir($q))
                ->toBase()
                ->selectRaw('id, ? as tipo', [$tipo->value]),
            TipoPontoDeAtencao::cases(),
        );

        $consulta = array_shift($partes);
        foreach ($partes as $parte) {
            $consulta->unionAll($parte);
        }

        $porAtividade = [];
        foreach ($consulta->get() as $linha) {
            $porAtividade[(int) $linha->id][] = (string) $linha->tipo;
        }

        return array_map(
            fn (array $valores): array => array_values(array_filter(
                TipoPontoDeAtencao::cases(),
                fn (TipoPontoDeAtencao $tipo): bool => in_array($tipo->value, $valores, true),
            )),
            $porAtividade,
        );
    }

    // ── Juncao ────────────────────────────────────────────────────────────

    /**
     * Na mesma operacao, as linhas de um mesmo registro viram uma: created + updated(s) e um
     * created com os valores finais; updated + updated, um updated com as mudancas combinadas
     * (primeiro "antes", ultimo "depois"; o campo que volta ao inicio sai). Exclusao e registro
     * manual nao se juntam. Os pontos de atencao da linha juntada sao a uniao dos originais.
     * So leitura: nada muda no banco.
     *
     * @param  Collection<int, Atividade>  $lista
     * @param  array<int, list<TipoPontoDeAtencao>>  $tipos
     * @return array{0: Collection<int, Atividade>, 1: array<int, list<TipoPontoDeAtencao>>}
     */
    private function juntarDoMesmoRegistro(Collection $lista, array $tipos): array
    {
        $grupos = [];
        $posicao = [];

        foreach ($lista as $atividade) {
            if (! $this->juntavel($atividade)) {
                $grupos[] = [$atividade];

                continue;
            }

            $chave = self::operacaoDe($atividade).'|'.$atividade->subject_type.'|'.$atividade->subject_id;
            if (isset($posicao[$chave])) {
                $grupos[$posicao[$chave]][] = $atividade;
            } else {
                $posicao[$chave] = count($grupos);
                $grupos[] = [$atividade];
            }
        }

        $juntas = [];
        foreach ($grupos as $grupo) {
            if (count($grupo) === 1) {
                $juntas[] = $grupo[0];

                continue;
            }

            usort($grupo, fn (Atividade $a, Atividade $b): int => (int) $a->id <=> (int) $b->id);
            $junta = $this->juntar($grupo);
            $uniao = [];
            foreach ($grupo as $original) {
                array_push($uniao, ...($tipos[(int) $original->id] ?? []));
            }
            $tipos[(int) $junta->id] = array_values(array_filter(
                TipoPontoDeAtencao::cases(),
                fn (TipoPontoDeAtencao $tipo): bool => in_array($tipo, $uniao, true),
            ));
            $juntas[] = $junta;
        }

        return [new Collection($juntas), $tipos];
    }

    private function juntavel(Atividade $atividade): bool
    {
        return $atividade->batch_uuid !== null
            && is_numeric($atividade->subject_id)
            && $atividade->subject_type !== null
            && DescricaoAtividade::tryFrom((string) $atividade->description) === null
            && in_array($this->evento($atividade), ['created', 'updated'], true);
    }

    /**
     * @param  list<Atividade>  $grupo  do mesmo registro, por ordem de gravacao
     */
    private function juntar(array $grupo): Atividade
    {
        $criado = false;
        $novos = [];
        $antigos = [];

        foreach ($grupo as $atividade) {
            [$n, $a] = $this->diff($atividade);
            if ($this->evento($atividade) === 'created') {
                $criado = true;
            }
            foreach ($n as $campo => $valor) {
                if (! array_key_exists($campo, $antigos)) {
                    $antigos[$campo] = array_key_exists($campo, $a) ? $a[$campo] : null;
                }
                $novos[$campo] = $valor;
            }
        }

        $junta = clone $grupo[0];
        $propriedades = collect($junta->properties instanceof Collection ? $junta->properties->all() : []);

        if ($criado) {
            $junta->event = 'created';
            $propriedades->forget('old');
        } else {
            foreach ($antigos as $campo => $antes) {
                if (self::igual($antes, $novos[$campo])) {
                    unset($antigos[$campo], $novos[$campo]);
                }
            }
            $junta->event = 'updated';
            $propriedades->put('old', $antigos);
        }

        $junta->properties = $propriedades->put('attributes', $novos);

        return $junta;
    }

    private static function igual(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        return is_numeric($a) && is_numeric($b) ? (float) $a === (float) $b : false;
    }

    // ── Uma atividade ─────────────────────────────────────────────────────

    /**
     * @param  list<TipoPontoDeAtencao>  $tipos
     * @return array{0: Atividade, 1: LinhaAuditoria, 2: array{int, int, int}, 3: array{registro: Registro, descritor: Descritor, quem: string}}
     */
    private function narrarUma(Atividade $atividade, Referencias $referencias, Formatador $formatador, array $tipos): array
    {
        $descritor = $this->descritorDe($atividade->subject_type);
        $manual = DescricaoAtividade::tryFrom((string) $atividade->description);
        [$pessoaId, $pessoa, $quem, $tipoAtor] = $this->pessoa($atividade, $referencias, $manual);

        [$novos, $antigos] = $this->diff($atividade);
        $subjectId = is_numeric($atividade->subject_id) ? (int) $atividade->subject_id : null;
        $atual = $subjectId !== null ? ($referencias->registro($descritor->modelo(), $subjectId) ?? []) : [];
        $registro = new Registro($subjectId, [...$atual, ...$antigos, ...$novos], $descritor, $formatador);
        $evento = $this->evento($atividade);

        if ($manual !== null) {
            [$frase, $mudancas] = $this->manuais->narrar($manual, $quem, $atividade, $registro, $referencias);
            $relevancia = 2;
        } elseif ($evento !== null) {
            $frase = $this->fraseDoEvento($evento, $quem, $descritor, $registro, $novos, $antigos, $formatador);
            $mudancas = $this->mudancasDoEvento($evento, $descritor, $novos, $antigos, $formatador);
            $relevancia = match (true) {
                $evento === 'updated' && $descritor->verboDaAlteracao($novos) !== null => 3,
                $evento === 'updated' => 1,
                default => 2,
            };
        } else {
            $frase = (string) $atividade->description;
            $mudancas = [];
            $relevancia = 2;
        }

        $momento = CarbonImmutable::instance($atividade->created_at ?? now())->setTimezone((string) config('auditoria.fuso'));
        $requestId = $atividade->properties instanceof Collection ? $atividade->properties->get('request_id') : null;

        $linha = new LinhaAuditoria(
            id: (int) $atividade->id,
            momento: $momento,
            hora: $momento->format('H:i'),
            pessoaId: $pessoaId,
            pessoa: $pessoa,
            tipoAtor: $tipoAtor,
            frase: $frase,
            modulo: ModuloAuditoria::doTipoDeRegistro($atividade->subject_type),
            entidade: $atividade->subject_type !== null ? Str::ucfirst(Formatador::semArtigo($descritor->entidade())) : null,
            unidade: is_numeric($atividade->empresa_id) ? $referencias->nome(Empresa::class, (int) $atividade->empresa_id) : null,
            categoria: CategoriaAuditoria::tryFrom((string) $atividade->log_name),
            tiposDeAtencao: $tipos,
            mudancas: $mudancas,
            ip: $atividade->ip,
            navegador: $atividade->navegador,
            requestId: is_string($requestId) ? $requestId : null,
            operacao: $atividade->batch_uuid,
        );

        return [$atividade, $linha, [$relevancia, $descritor->peso(), (int) $atividade->id], ['registro' => $registro, 'descritor' => $descritor, 'quem' => $quem]];
    }

    /**
     * Quem fez: [id, como aparece, como abre a frase]. Logado, o nome da EPOCA (`causer_nome`,
     * gravado na hora) — trocar o proprio nome depois nao reescreve o passado; so linha antiga,
     * sem a foto, usa o nome atual. Sem ninguem logado: o suporte (redefinicao do 2FA pelo
     * comando), alguem nao identificado (tentativa de entrada — nao foi o sistema) ou o sistema
     * (console, fila). O sujeito da frase sai do ramo, nunca do texto: uma pessoa chamada
     * "Sistema" continua sendo uma pessoa.
     *
     * @return array{0: ?int, 1: string, 2: string, 3: TipoAtor}
     */
    private function pessoa(Atividade $atividade, Referencias $referencias, ?DescricaoAtividade $manual): array
    {
        if ($this->causadoPorUsuario($atividade)) {
            $id = (int) $atividade->causer_id;
            $nome = $atividade->causer_nome ?: ($referencias->nome(Usuario::class, $id) ?? "Usuário #{$id}");

            return [$id, $nome, $nome, TipoAtor::Pessoa];
        }

        return match (true) {
            $manual === DescricaoAtividade::DoisFatoresRedefinidoPeloSuporte => [null, 'Suporte', 'O suporte', TipoAtor::Suporte],
            // Sem causador, so o comando do suporte desliga (pela tela, sempre ha um Admin).
            $manual === DescricaoAtividade::RedeDeixouDeExigirComputadorAutorizado => [null, 'Suporte', 'O suporte', TipoAtor::Suporte],
            $manual?->ehTentativaDeEntrada() === true => [null, 'Não identificado', 'Alguém não identificado', TipoAtor::NaoIdentificado],
            default => [null, 'Sistema', 'O sistema', TipoAtor::Sistema],
        };
    }

    private function causadoPorUsuario(Atividade $atividade): bool
    {
        return $atividade->causer_type === (new Usuario)->getMorphClass() && is_numeric($atividade->causer_id);
    }

    private function evento(Atividade $atividade): ?string
    {
        foreach ([$atividade->event, $atividade->description] as $candidato) {
            if (in_array($candidato, self::EVENTOS, true)) {
                return $candidato;
            }
        }

        return null;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} [novos, antigos] */
    private function diff(Atividade $atividade): array
    {
        $propriedades = $atividade->properties instanceof Collection ? $atividade->properties : new Collection;
        $novos = $propriedades->get('attributes');
        $antigos = $propriedades->get('old');

        return [is_array($novos) ? $novos : [], is_array($antigos) ? $antigos : []];
    }

    /**
     * @param  array<string, mixed>  $novos
     * @param  array<string, mixed>  $antigos
     */
    private function fraseDoEvento(string $evento, string $quem, Descritor $descritor, Registro $registro, array $novos, array $antigos, Formatador $formatador): string
    {
        $propria = $descritor->frase($evento, $quem, $registro, $novos);
        if ($propria !== null) {
            return $propria;
        }

        $identificacao = $descritor->identificacao($registro);
        $alvo = "{$descritor->entidade()} {$identificacao}";
        $destaque = $descritor->destaque($registro);

        if ($evento === 'created') {
            return "{$quem} {$descritor->verboDaCriacao()} {$alvo}".($destaque !== null ? " — {$destaque}" : '');
        }

        if ($evento === 'deleted') {
            return "{$quem} excluiu {$alvo}".($destaque !== null ? " ({$destaque})" : '');
        }

        $verbo = $descritor->verboDaAlteracao($novos);
        if ($verbo !== null) {
            return "{$quem} {$verbo} {$alvo}".($destaque !== null ? " — {$destaque}" : '');
        }

        $rotulados = array_values(array_filter(
            array_keys($descritor->campos()),
            fn (string $campo): bool => array_key_exists($campo, $novos),
        ));

        if (count($rotulados) === 1 && Formatador::mascarado($rotulados[0])) {
            return "{$quem} alterou ".self::campoNaFrase($descritor->campos()[$rotulados[0]]).' '
                .self::de($descritor->entidade())." {$identificacao}";
        }

        if (count($rotulados) === 1) {
            $campo = $rotulados[0];
            $antes = $formatador->formatar($descritor, $campo, $antigos[$campo] ?? null) ?? '(vazio)';
            $depois = $formatador->formatar($descritor, $campo, $novos[$campo]) ?? '(vazio)';

            return "{$quem} alterou ".self::campoNaFrase($descritor->campos()[$campo]).' '
                .self::de($descritor->entidade())." {$identificacao} de {$antes} para {$depois}";
        }

        if (count($rotulados) > 1) {
            $nomes = array_map(fn (string $campo): string => Formatador::semArtigo($descritor->campos()[$campo]), $rotulados);

            return "{$quem} alterou {$alvo} (".self::lista($nomes).')';
        }

        return "{$quem} alterou {$alvo}";
    }

    /**
     * Cada campo que mudou, rotulado e formatado: os conhecidos do descritor primeiro, na
     * ordem dele; os demais (coluna nova, sem rotulo) depois, com o nome humanizado.
     *
     * @param  array<string, mixed>  $novos
     * @param  array<string, mixed>  $antigos
     * @return list<Mudanca>
     */
    private function mudancasDoEvento(string $evento, Descritor $descritor, array $novos, array $antigos, Formatador $formatador): array
    {
        $campos = match ($evento) {
            'created' => array_keys($novos),
            'deleted' => array_keys($antigos),
            default => array_values(array_unique([...array_keys($novos), ...array_keys($antigos)])),
        };
        $campos = array_values(array_diff($campos, [...self::OCULTOS, ...$descritor->ocultos()]));

        $conhecidos = array_values(array_intersect(array_keys($descritor->campos()), $campos));
        $mudancas = [];

        foreach ([...$conhecidos, ...array_diff($campos, $conhecidos)] as $campo) {
            $antes = $evento === 'created' ? null : $formatador->formatar($descritor, $campo, $antigos[$campo] ?? null);
            $depois = $evento === 'deleted' ? null : $formatador->formatar($descritor, $campo, $novos[$campo] ?? null);

            // Mascarado, "valor oculto" dos dois lados ainda e uma mudanca: o campo esta no
            // diff porque mudou.
            if ($antes === $depois && ! ($antes !== null && Formatador::mascarado($campo))) {
                continue;
            }

            $mudancas[] = new Mudanca($formatador->rotulo($descritor, $campo), $antes, $depois);
        }

        return $mudancas;
    }

    // ── Operacoes ─────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, array{0: Atividade, 1: LinhaAuditoria, 2: array{int, int, int}, 3: array{registro: Registro, descritor: Descritor, quem: string}}>  $narradas
     * @return Collection<int, LinhaAuditoria>
     */
    private function agrupar(Collection $narradas): Collection
    {
        $operacoes = [];
        foreach ($narradas as $narrada) {
            $operacoes[self::operacaoDe($narrada[0])][] = $narrada;
        }

        return collect(array_values($operacoes))->map(function (array $itens): LinhaAuditoria {
            usort($itens, fn (array $a, array $b): int => $b[2] <=> $a[2]);
            $cobranca = $this->cobrancaDoAtendimento($itens);
            if ($cobranca !== null) {
                $itens = [$cobranca[0], ...array_filter($itens, fn (array $item): bool => $item !== $cobranca[0])];
            }

            $principal = array_shift($itens);
            usort($itens, fn (array $a, array $b): int => $a[2][2] <=> $b[2][2]);
            $linha = $cobranca !== null ? $principal[1]->comFrase($cobranca[1]) : $principal[1];

            return $linha->comSubItens(array_map(fn (array $item): LinhaAuditoria => $item[1], $itens));
        });
    }

    /**
     * "Finalizar e cobrar": o agendamento vai para finalizado e a mesma operacao cria o titulo
     * (Pagamento) daquele agendamento. A principal passa a ser o titulo — o dinheiro — com a
     * frase da cobranca; o "finalizou" fica entre os sub-itens. O valor e o que a trilha gravou
     * na criacao do titulo, nunca o estado atual do banco.
     *
     * @param  list<array{0: Atividade, 1: LinhaAuditoria, 2: array{int, int, int}, 3: array{registro: Registro, descritor: Descritor, quem: string}}>  $itens
     * @return array{0: array, 1: string}|null [titulo (principal), frase]
     */
    private function cobrancaDoAtendimento(array $itens): ?array
    {
        $tipoAgendamento = (new Agendamento)->getMorphClass();
        $tipoPagamento = (new Pagamento)->getMorphClass();

        foreach ($itens as $agendamento) {
            $a = $agendamento[0];
            if ($a->subject_type !== $tipoAgendamento || $this->evento($a) !== 'updated'
                || ($this->diff($a)[0]['status'] ?? null) !== StatusAgendamento::Finalizado->value) {
                continue;
            }

            foreach ($itens as $titulo) {
                $p = $titulo[0];
                $atributos = $this->diff($p)[0];
                if ($p->subject_type !== $tipoPagamento || $this->evento($p) !== 'created'
                    || ! is_numeric($atributos['agendamento_id'] ?? null)
                    || (int) $atributos['agendamento_id'] !== (int) $a->subject_id
                    || ! isset($atributos['valor_total'])) {
                    continue;
                }

                $ctx = $agendamento[3];
                $valor = Formatador::dinheiro($atributos['valor_total']);

                return [$titulo, "{$ctx['quem']} cobrou o atendimento {$ctx['descritor']->identificacao($ctx['registro'])} — {$valor}"];
            }
        }

        return null;
    }

    /** A operacao da atividade: o lote, ou a propria linha quando nao ha lote (console, GET). */
    private static function operacaoDe(Atividade $atividade): string
    {
        return $atividade->batch_uuid ?: 'linha:'.$atividade->id;
    }

    /**
     * Rotulo com artigo entra como e ("o preço"); sem artigo ("atende clientes", "permite
     * parcelar") nao cabe em "alterou X do ..." e vira `o campo «Atende clientes»`.
     */
    private static function campoNaFrase(string $rotulo): string
    {
        return preg_match('/^(o|a|os|as) /u', $rotulo) === 1 ? $rotulo : 'o campo «'.Str::ucfirst($rotulo).'»';
    }

    /** "o serviço" -> "do serviço"; "a despesa" -> "da despesa". */
    private static function de(string $entidade): string
    {
        return preg_match('/^(o|a|os|as) (.*)$/u', $entidade, $partes) === 1
            ? "d{$partes[1]} {$partes[2]}"
            : "de {$entidade}";
    }

    /** @param list<string> $itens "a, b e c" */
    private static function lista(array $itens): string
    {
        $ultimo = array_pop($itens);

        return $itens === [] ? (string) $ultimo : implode(', ', $itens).' e '.$ultimo;
    }
}
