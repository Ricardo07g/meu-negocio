<?php

declare(strict_types=1);

namespace Tests\Feature\Busca;

use Database\Factories\{ClienteFactory, ProdutoFactory, ServicoFactory};
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A busca nao diferencia maiuscula de minuscula e trata `%`/`_` digitados como texto.
 * No Postgres o LIKE diferencia caixa e o curinga do usuario vazava para o padrao;
 * `whereLike` + `Busca::termo` resolvem os dois em qualquer banco.
 */
class BuscaSemDiferenciarMaiusculaTest extends TestCase
{
    use RefreshDatabase;

    private int $redeId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redeId = $this->criarRedeAutenticada()['rede']->id;
    }

    /** @return array<string, array{0: string, 1: string}> nome do caso => [rota, entidade] */
    public static function buscas(): array
    {
        return [
            'clientes.buscar' => ['clientes.buscar', 'cliente'],
            'clientes.index' => ['clientes.index', 'cliente'],
            'produtos.buscar' => ['produtos.buscar', 'produto'],
            'servicos.buscar' => ['servicos.buscar', 'servico'],
        ];
    }

    private function criar(string $tipo, string $nome): void
    {
        $factory = match ($tipo) {
            'cliente' => ClienteFactory::new(),
            'produto' => ProdutoFactory::new(),
            'servico' => ServicoFactory::new(),
        };
        $factory->create(['rede_id' => $this->redeId, 'nome' => $nome]);
    }

    /** @return list<string> nomes encontrados */
    private function buscar(string $rota, string $q): array
    {
        $resposta = $this->get(route($rota, ['q' => $q]), ['Accept' => 'application/json'])->assertOk();

        return $rota === 'clientes.index'
            ? $this->nomesDaListagem($resposta->getContent())
            : array_column($resposta->json(), 'nome');
    }

    /** A listagem e HTML: devolve apenas os nomes de teste que aparecem nela. */
    private function nomesDaListagem(string $html): array
    {
        return array_values(array_filter(
            ['Ana Souza', 'Érica Lima', 'João Silva', 'Plano 500', 'Desconto 50%'],
            fn (string $nome) => str_contains($html, e($nome)),
        ));
    }

    #[DataProvider('buscas')]
    public function test_busca_ignora_maiuscula(string $rota, string $tipo): void
    {
        $this->criar($tipo, 'Ana Souza');

        $this->assertSame(['Ana Souza'], $this->buscar($rota, 'ana'));
    }

    #[DataProvider('buscas')]
    public function test_busca_ignora_maiuscula_acentuada(string $rota, string $tipo): void
    {
        $this->criar($tipo, 'Érica Lima');

        $this->assertSame(['Érica Lima'], $this->buscar($rota, 'ÉRICA'));
    }

    /**
     * A letra acentuada fica no meio da palavra e so o termo esta em maiuscula: `ilike` com
     * collation `C` nao casa `Ã` com `ã` (o caso "ÉRICA" acima passa ate assim, porque o `É`
     * ja esta maiusculo nos dois lados). Prova o locale do banco; no SQLite o LIKE so ignora
     * maiuscula ASCII, entao isto vale a partir da troca.
     */
    #[DataProvider('buscas')]
    public function test_busca_ignora_maiuscula_de_acentuada_no_meio_da_palavra(string $rota, string $tipo): void
    {
        $this->criar($tipo, 'João Silva');

        $this->assertSame(['João Silva'], $this->buscar($rota, 'JOÃO'));
    }

    /**
     * Vale para Postgres/MySQL (os bancos-alvo): no SQLite, onde o LIKE nao usa `\` como escape,
     * `%` segue curinga ate a troca de banco (ver `Busca::termo` e o ADR-0027).
     */
    #[DataProvider('buscas')]
    public function test_curinga_digitado_e_literal(string $rota, string $tipo): void
    {
        $this->criar($tipo, 'Plano 500');
        $this->criar($tipo, 'Desconto 50%');

        $this->assertSame(['Desconto 50%'], $this->buscar($rota, '50%'));
    }
}
