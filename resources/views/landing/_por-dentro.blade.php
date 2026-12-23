{{--
    6.5 Por dentro: telas DESENHADAS em HTML (nao capturas: as etapas 2 e 3 vao mudar as telas internas).
    Abas (resources/js/landing.js): sem JS, a lista de abas fica escondida e os quatro paineis aparecem
    um embaixo do outro; com JS, so o escolhido aparece e as setas trocam de aba.
--}}
@php
    $abas = ['agenda' => 'Agenda', 'venda' => 'Venda', 'caixa' => 'Caixa do dia', 'financeiro' => 'Financeiro'];
    $tela = 'overflow-hidden rounded-3xl border border-linha bg-white shadow-2xl shadow-brand-600/10';
    $topoDaTela = 'flex flex-wrap items-center justify-between gap-3 border-b border-linha px-5 py-4 font-display text-[17px] font-extrabold';
@endphp
<section id="por-dentro" class="mn-malha py-20 sm:py-24">
    <div class="mx-auto max-w-6xl px-5">
        <div class="mx-auto mb-9 max-w-[720px] text-center">
            <span class="mn-rotulo">Por dentro</span>
            <h2 class="mn-titulo-secao">Veja como é usar no dia a dia</h2>
            <p class="mn-lead">Escolha uma aba para ver.</p>
        </div>

        <div data-abas>
            <div role="tablist" aria-label="Telas do sistema" data-abas-lista hidden class="mb-6 flex flex-wrap justify-center gap-2">
                @foreach($abas as $chave => $rotulo)
                    <button type="button" role="tab" id="aba-{{ $chave }}" aria-controls="painel-{{ $chave }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" tabindex="{{ $loop->first ? '0' : '-1' }}"
                            class="h-11 rounded-full border-[1.5px] border-borda bg-white px-5 text-[15px] font-bold text-ink transition aria-selected:border-ink aria-selected:bg-ink aria-selected:text-white">{{ $rotulo }}</button>
                @endforeach
            </div>

            <div class="grid gap-6">
                {{-- Agenda da semana --}}
                <div role="tabpanel" id="painel-agenda" aria-labelledby="aba-agenda" tabindex="0" class="{{ $tela }}">
                    <div class="{{ $topoDaTela }}">Agenda · Semana de 21 a 26 de dezembro <span class="mn-pilula mn-pilula-solida h-10 px-4 font-sans text-sm" aria-hidden="true">+ Novo agendamento</span></div>
                    <div class="overflow-x-auto">
                        <div class="grid min-w-[680px] grid-cols-[60px_repeat(6,1fr)] text-[13px]" aria-hidden="true">
                            <div class="h-10 border-r border-b border-linha"></div>
                            @foreach(['Seg 21', 'Ter 22', 'Qua 23', 'Qui 24', 'Sex 25', 'Sáb 26'] as $dia)
                                <div class="h-10 border-r border-b border-linha pt-2.5 text-center font-extrabold text-ink">{{ $dia }}</div>
                            @endforeach
                            @foreach([
                                '09:00' => [['Maria S.', 'Limpeza de pele', 'a'], null, ['Carla M.', 'Drenagem', 'v'], null, null, ['Rita A.', 'Escova', 'a']],
                                '10:00' => [null, ['João P.', 'Massagem', 'l'], null, ['Bia F.', 'Corte', 'a'], null, null],
                                '11:00' => [['Lia R.', 'Fisioterapia', 'v'], null, null, null, null, ['Paulo T.', 'Barba', 'l']],
                                '14:00' => [null, ['Ana L.', 'Corte e escova', 'a'], ['Encaixe', null, 'r'], null, null, null],
                            ] as $hora => $linha)
                                <div class="h-[54px] border-r border-b border-linha p-1.5 text-cinza">{{ $hora }}</div>
                                @foreach($linha as $ev)
                                    <div class="relative h-[54px] border-r border-b border-linha">
                                        @if($ev)
                                            <span @class(['absolute inset-[3px] rounded-[9px] px-2 py-1 text-xs leading-tight font-bold',
                                                'bg-brand-500 text-white' => $ev[2] === 'a', 'bg-accent text-white' => $ev[2] === 'v',
                                                'bg-amarelo-400 text-amarelo-800' => $ev[2] === 'l', 'bg-brand-200 text-brand-700' => $ev[2] === 'r'])>{{ $ev[0] }}@if($ev[1])<br>{{ $ev[1] }}@endif</span>
                                        @endif
                                    </div>
                                @endforeach
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Venda: carrinho, total e forma de pagamento --}}
                <div role="tabpanel" id="painel-venda" aria-labelledby="aba-venda" tabindex="0" class="{{ $tela }}">
                    <div class="{{ $topoDaTela }}">Nova venda · Cliente: Maria S.</div>
                    <div class="grid gap-6 p-5 md:grid-cols-[1.4fr_1fr]" aria-hidden="true">
                        <div class="divide-y divide-linha rounded-2xl border border-linha">
                            @foreach([['Limpeza de pele', 'Serviço · Ana L.', 'R$ 150,00'], ['Hidratante facial 50 ml', 'Produto · 1 un.', 'R$ 45,00'], ['Protetor solar FPS 50', 'Produto · 1 un.', 'R$ 62,00']] as [$item, $detalhe, $valor])
                                <div class="flex items-center justify-between gap-3 px-4 py-3 text-[15px]"><span><b class="block">{{ $item }}</b><span class="text-[13px] text-cinza">{{ $detalhe }}</span></span><b>{{ $valor }}</b></div>
                            @endforeach
                        </div>
                        <div class="rounded-2xl bg-fundo p-5 text-[15px]">
                            <div class="flex justify-between text-ink-soft"><span>Subtotal</span><span>R$ 257,00</span></div>
                            <div class="mt-1.5 flex justify-between text-ink-soft"><span>Desconto</span><span>− R$ 7,00</span></div>
                            <div class="mt-3 flex justify-between border-t border-linha pt-3 font-display text-2xl font-extrabold"><span>Total</span><span>R$ 250,00</span></div>
                            <div class="mt-4 text-[13px] font-bold text-ink-soft">Forma de pagamento</div>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <span class="rounded-full bg-ink px-3.5 py-1.5 text-sm font-bold text-white">Pix</span>
                                <span class="rounded-full border border-borda bg-white px-3.5 py-1.5 text-sm font-bold">Cartão de crédito</span>
                                <span class="rounded-full border border-borda bg-white px-3.5 py-1.5 text-sm font-bold">Dinheiro</span>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Caixa do dia --}}
                <div role="tabpanel" id="painel-caixa" aria-labelledby="aba-caixa" tabindex="0" class="{{ $tela }}">
                    <div class="{{ $topoDaTela }}"><span>Caixa do dia <x-landing.selo-pro /></span><span class="font-sans text-sm font-semibold text-cinza">Aberto às 08:30 por Ana L.</span></div>
                    <div class="grid gap-3 p-5 sm:grid-cols-4" aria-hidden="true">
                        @foreach([['Abertura', 'R$ 200,00', 'bg-fundo'], ['Entradas', 'R$ 1.840,00', 'bg-accent-soft'], ['Saídas', 'R$ 120,00', 'bg-amarelo-50'], ['Saldo', 'R$ 1.920,00', 'bg-brand-50']] as [$rotulo, $valor, $fundo])
                            <div class="rounded-2xl {{ $fundo }} p-4"><div class="text-[13px] font-bold text-ink-soft">{{ $rotulo }}</div><div class="font-display text-[22px] font-extrabold">{{ $valor }}</div></div>
                        @endforeach
                        <div class="divide-y divide-linha rounded-2xl border border-linha sm:col-span-4">
                            @foreach([['10:42', 'Venda · Maria S.', 'Pix', '+ R$ 250,00'], ['12:10', 'Sangria', 'Dinheiro', '− R$ 120,00'], ['15:25', 'Venda · João P.', 'Cartão de crédito', '+ R$ 180,00']] as [$hora, $descricao, $forma, $valor])
                                <div class="flex items-center justify-between gap-3 px-4 py-3 text-[15px]"><span><b>{{ $hora }}</b> · {{ $descricao }} <span class="text-[13px] text-cinza">({{ $forma }})</span></span><b>{{ $valor }}</b></div>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Financeiro: parcelas a receber --}}
                <div role="tabpanel" id="painel-financeiro" aria-labelledby="aba-financeiro" tabindex="0" class="{{ $tela }}">
                    <div class="{{ $topoDaTela }}"><span>Financeiro · A receber <x-landing.selo-pro /></span><span class="font-sans text-sm font-semibold text-cinza">Dezembro</span></div>
                    <div class="overflow-x-auto p-5" aria-hidden="true">
                        <div class="min-w-[560px] divide-y divide-linha rounded-2xl border border-linha text-[15px]">
                            @foreach([
                                ['Bia F.', 'Parcela 1 de 3', '05/12', 'R$ 120,00', 'Paga', 'bg-accent-soft text-accent-700'],
                                ['Bia F.', 'Parcela 2 de 3', '05/01', 'R$ 120,00', 'A vencer', 'bg-brand-50 text-brand-700'],
                                ['Carla M.', 'Parcela única', '20/12', 'R$ 300,00', 'Vence hoje', 'bg-amarelo-50 text-amarelo-700'],
                                ['Paulo T.', 'Parcela 2 de 2', '15/12', 'R$ 90,00', 'Paga em parte', 'bg-fundo text-ink-soft'],
                            ] as [$cliente, $parcela, $vencimento, $valor, $situacao, $cor])
                                <div class="grid grid-cols-[1.3fr_1fr_0.8fr_0.9fr_1fr] items-center gap-3 px-4 py-3"><b>{{ $cliente }}</b><span class="text-ink-soft">{{ $parcela }}</span><span>{{ $vencimento }}</span><b>{{ $valor }}</b><span class="justify-self-start rounded-full px-3 py-1 text-[13px] font-bold {{ $cor }}">{{ $situacao }}</span></div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
