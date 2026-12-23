<?php

declare(strict_types=1);

namespace App\Modules\Auditoria\Narrador;

use Illuminate\Database\Eloquent\Model;

/**
 * Como a auditoria fala de um model: o nome da entidade, os rotulos dos campos, o que e
 * dinheiro, que campo aponta para que model, como o registro e chamado e quais mudancas de
 * estado viram verbo ("cancelou", "estornou").
 *
 * Um descritor por model em `Descritores\{NomeDoModel}`, achado pelo nome — sem um mapa
 * global. Fica na Auditoria (e nao em cada model) porque e texto de leitura do relatorio, nao
 * regra do dominio. Tipos que o model ja declara (enum, data, booleano) vem dos casts dele.
 */
abstract class Descritor
{
    /** @return class-string<Model> */
    abstract public function modelo(): string;

    /** A entidade com o artigo, em minusculas: "a venda", "o serviço". */
    abstract public function entidade(): string;

    /** Coluna que da nome ao registro ("nome", "descricao"), ou null (vira "#id"). */
    public function campoNome(): ?string
    {
        return null;
    }

    /**
     * Rotulos dos campos que o dono le, com o artigo ("o preço") — sem artigo ("permite
     * parcelar") a frase de um campo so diz `o campo «Permite parcelar»`. Campo fora daqui nao
     * entra nas frases, mas aparece no detalhe com o nome da coluna humanizado.
     *
     * @return array<string, string>
     */
    public function campos(): array
    {
        return [];
    }

    /** @return list<string> campos em reais */
    public function dinheiro(): array
    {
        return [];
    }

    /** @return list<string> campos em percentual */
    public function percentuais(): array
    {
        return [];
    }

    /**
     * Campos em percentual no formato da tela de venda e do perfil ("7,5%", "10%" —
     * `App\Support\Percentual`), como o limite de desconto (ADR-0039).
     *
     * @return list<string>
     */
    public function percentuaisCurtos(): array
    {
        return [];
    }

    /**
     * Data e hora marcadas pelo usuario (relogio de parede, gravadas sem fuso) — nao passam
     * pela conversao de UTC para o fuso da auditoria, como os instantes (`now()`).
     *
     * @return list<string>
     */
    public function horariosMarcados(): array
    {
        return [];
    }

    /**
     * Campo que aponta para outro registro => o model dele. O nome e buscado em lote e
     * sempre dentro da rede.
     *
     * @return array<string, class-string<Model>>
     */
    public function referencias(): array
    {
        return [];
    }

    /**
     * Valores com texto fixo (campo => valor => texto), quando o cast do model nao diz: o dia
     * da semana numerico, o tipo sem rotulo.
     *
     * @return array<string, array<int|string, string>>
     */
    public function traducoes(): array
    {
        return [];
    }

    /**
     * Model sem rede (catalogo do sistema, como o Plano): a busca do nome nao filtra rede.
     * So para models que nao guardam dado de cliente.
     */
    public function global(): bool
    {
        return false;
    }

    /** @return list<string> campos que nao vao nem para o detalhe (alem de id, rede, unidade e carimbos) */
    public function ocultos(): array
    {
        return [];
    }

    /**
     * Peso na operacao: entre as linhas de um mesmo lote, a do model mais pesado vira a
     * principal (a venda, nao a parcela que nasceu com ela).
     */
    public function peso(): int
    {
        return 0;
    }

    public function verboDaCriacao(): string
    {
        return 'criou';
    }

    /**
     * Colunas que o Narrador le do registro para nomea-lo (alem do `campoNome`), numa
     * consulta por tipo para a pagina inteira.
     *
     * @return list<string>
     */
    protected function colunasDaIdentificacao(): array
    {
        return [];
    }

    /** @return list<string> */
    final public function colunas(): array
    {
        return array_values(array_unique(array_filter([$this->campoNome(), ...$this->colunasDaIdentificacao()])));
    }

    /** @return array<string, string> valor do status => verbo ("cancelado" => "cancelou") */
    protected function verbosDeStatus(): array
    {
        return [];
    }

    /**
     * Verbo de uma alteracao que muda o estado do registro, ou null (alteracao comum).
     *
     * @param  array<string, mixed>  $novos  os campos alterados, com o valor novo
     */
    public function verboDaAlteracao(array $novos): ?string
    {
        $status = $novos['status'] ?? null;

        if (is_string($status) && isset($this->verbosDeStatus()[$status])) {
            return $this->verbosDeStatus()[$status];
        }

        if (array_key_exists('ativo', $novos)) {
            return $novos['ativo'] ? 'reativou' : 'desativou';
        }

        return null;
    }

    /** Como o registro e chamado logo depois da entidade: "'Corte'", "#123 de Ana". */
    public function identificacao(Registro $registro): string
    {
        $nome = $this->campoNome() !== null ? $registro->texto($this->campoNome()) : null;

        return $nome !== null ? "'{$nome}'" : $registro->numero();
    }

    /** Valor em destaque no fim da frase ("R$ 150,00"), ou null. */
    public function destaque(Registro $registro): ?string
    {
        return null;
    }

    /**
     * Frase propria para o evento (created/updated/deleted), ou null para a padrao.
     *
     * @param  array<string, mixed>  $novos
     */
    public function frase(string $evento, string $quem, Registro $registro, array $novos): ?string
    {
        return null;
    }
}
