{{-- 6.4 Recursos em mosaico. Selo Pro em tudo que mora em `verificar.plano:*` (caixa, financeiro, estoque, IA, maquininha, recebiveis). --}}
@php
    $peca = 'mn-reveal relative overflow-hidden rounded-3xl border border-linha bg-white p-6';
    $icone = 'flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-brand-50 text-brand-600';
    $titulo = 'font-display text-[21px] font-extrabold';
@endphp
<section id="recursos" class="mx-auto max-w-6xl px-5 py-20 sm:py-24">
    <div class="mx-auto mb-11 max-w-[720px] text-center">
        <span class="mn-rotulo">Recursos</span>
        <h2 class="mn-titulo-secao">Do agendamento ao caixa, sem trocar de sistema</h2>
        <p class="mn-lead">Os módulos conversam entre si: o atendimento finalizado já cobra, lança no financeiro e baixa o estoque.</p>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 lg:auto-rows-[200px]">
        <article class="{{ $peca }} bg-gradient-to-b from-brand-50/70 to-white sm:col-span-2 lg:row-span-2">
            <div class="{{ $icone }}"><x-landing.icone nome="calendario" :tamanho="24" /></div>
            <h3 class="{{ $titulo }} mt-3.5 mb-1.5">Agenda por profissional</h3>
            <p class="text-leitura text-ink-soft">Horário de funcionamento da unidade, encaixe autorizado e cobrança na hora de finalizar o atendimento.</p>
            <div class="mt-6 grid grid-cols-[44px_repeat(5,1fr)] gap-1.5 text-xs font-bold text-cinza lg:absolute lg:inset-x-6 lg:bottom-6" aria-hidden="true">
                <span></span>
                @foreach(['Seg', 'Ter', 'Qua', 'Qui', 'Sex'] as $dia)<span>{{ $dia }}</span>@endforeach
                @foreach(['09h' => ['a', '', 'v', 'a', ''], '10h' => ['v', 'a', '', 'l', 'a'], '11h' => ['', 'l', 'a', '', 'v'], '14h' => ['r', 'a', 'v', 'a', '']] as $hora => $celulas)
                    <span class="self-center">{{ $hora }}</span>
                    @foreach($celulas as $c)
                        <span @class(['h-[30px] rounded-lg', 'bg-fundo' => $c === '', 'bg-brand-500' => $c === 'a', 'bg-accent' => $c === 'v', 'bg-amarelo-400' => $c === 'l', 'bg-brand-200' => $c === 'r'])></span>
                    @endforeach
                @endforeach
            </div>
        </article>

        @foreach([
            ['sacola', 'Vendas', false, 'Serviço avulso, em etapas ou produtos. À vista ou parcelado.'],
            ['caixa', 'Caixa do dia', true, 'Abertura, sangria, reforço e fechamento conferido.'],
            ['dinheiro', 'Financeiro', true, 'A receber e a pagar, com parcelas e baixa parcial.'],
            ['pacote', 'Estoque', true, 'A venda de produto baixa o estoque sozinha.'],
        ] as [$nomeIcone, $nome, $pro, $texto])
            <article class="{{ $peca }}">
                <div class="{{ $icone }}"><x-landing.icone :nome="$nomeIcone" /></div>
                <h3 class="{{ $titulo }} mt-3.5 mb-1.5">{{ $nome }}@if($pro) <x-landing.selo-pro />@endif</h3>
                <p class="text-leitura text-ink-soft">{{ $texto }}</p>
            </article>
        @endforeach

        <article class="{{ $peca }} bg-gradient-to-br from-white from-40% to-accent-soft sm:col-span-2">
            <div class="flex items-center gap-3.5">
                <div class="{{ $icone }} bg-accent-soft text-accent-700"><x-landing.icone nome="brilho" /></div>
                <h3 class="{{ $titulo }}">Análise da carteira por IA <x-landing.selo-pro /></h3>
            </div>
            <p class="mt-2.5 text-leitura text-ink-soft">Quem está sumindo, quem compra mais e quem acabou de chegar, explicado em português.</p>
            <div class="mt-3.5 flex flex-wrap gap-2 text-rotulo font-bold" aria-label="Exemplo de grupos de clientes">
                <span class="rounded-full bg-accent-soft px-3 py-1.5 text-accent-700">Campeões · 12</span>
                <span class="rounded-full bg-amarelo-50 px-3 py-1.5 text-amarelo-700">Em risco · 5</span>
                <span class="rounded-full bg-brand-50 px-3 py-1.5 text-brand-700">Novos · 8</span>
            </div>
        </article>

        <article class="{{ $peca }} sm:col-span-2">
            <div class="flex items-center gap-3.5">
                <div class="{{ $icone }}"><x-landing.icone nome="camadas" /></div>
                <h3 class="{{ $titulo }}">Várias unidades, uma conta</h3>
            </div>
            <p class="mt-2.5 text-leitura text-ink-soft">Clientes, serviços e produtos compartilhados; agenda, caixa e financeiro separados por unidade. Cada pessoa vê só o que o perfil dela permite.</p>
        </article>
    </div>

    <div class="mt-7 flex flex-wrap items-center justify-center gap-2.5">
        <span class="pr-1 text-leitura font-bold text-cinza">E também</span>
        @foreach([
            ['Taxa da maquininha por forma de pagamento', true], ['Recebíveis do cartão', true], ['Desconto com limite por perfil', false],
            ['Perfis de acesso por permissão', false], ['Painel do jeito de cada perfil', false], ['Fotos dos produtos', false],
            ['Exportação para Excel e PDF', false], ['Recibo da venda', false],
        ] as [$item, $pro])
            <span class="inline-flex items-center rounded-full border border-linha bg-fundo px-4 py-2 text-leitura font-semibold text-ink">{{ $item }}@if($pro) <x-landing.selo-pro />@endif</span>
        @endforeach
    </div>
</section>
