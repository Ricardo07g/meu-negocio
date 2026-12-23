{{-- 6.2 Topo. A vitrine e o painel desenhado em HTML: os numeros sao ilustracao. --}}
<section class="mx-auto grid max-w-6xl items-center gap-12 px-5 pt-28 pb-14 lg:grid-cols-[1fr_1.05fr] lg:pt-36 lg:pb-20">
    <div class="mn-rise">
        <span class="inline-flex items-center gap-2 rounded-full border border-brand-100 bg-white px-3.5 py-1.5 text-sm font-bold text-brand-700">
            <span class="h-2 w-2 rounded-full bg-accent" aria-hidden="true"></span>15 dias do plano Pro grátis, sem cartão
        </span>
        <h1 class="mt-5 mb-5 font-display text-[44px] leading-[1.04] font-extrabold tracking-tight sm:text-[60px]">
            Tudo do seu negócio <span class="text-brand-500">em um só lugar.</span>
        </h1>
        <p class="mn-lead max-w-[470px]">Agenda, vendas, financeiro, caixa e estoque conversando entre si. Feito para clínicas, salões, massoterapia e profissionais autônomos.</p>
        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
            <a href="{{ route('registrar') }}" class="mn-pilula mn-pilula-solida h-botao px-7 text-destaque">Começar grátis <x-landing.icone nome="seta" :tamanho="18" /></a>
            <a href="{{ route('login') }}" class="mn-pilula mn-pilula-borda h-botao px-7 text-destaque">Já tenho conta</a>
        </div>
        <ul class="mt-7 flex flex-wrap gap-x-5 gap-y-2 text-leitura font-semibold text-ink-soft">
            @foreach(['No computador e no celular', 'Várias unidades numa conta', 'Sem instalar nada', 'Código no celular para entrar'] as $item)
                <li class="inline-flex items-center gap-1.5"><span class="text-accent"><x-landing.icone nome="check" :tamanho="17" /></span>{{ $item }}</li>
            @endforeach
        </ul>
    </div>

    <div class="mn-rise relative sm:mx-6 lg:mx-0" style="--d: 120ms" aria-hidden="true">
        {{-- No celular, folga em cima e embaixo para os dois cartoes flutuantes nao cobrirem o painel. --}}
        <div class="mn-degrade mn-brilho-verde relative overflow-hidden rounded-cartao px-4 py-12 sm:p-6">
            <div class="relative z-10 rounded-2xl bg-white p-4 shadow-2xl shadow-noite/40 sm:p-5">
                <div class="mb-3.5 flex items-center justify-between font-display text-leitura font-extrabold">Painel de hoje <span class="font-sans text-rotulo font-semibold text-cinza">Unidade Centro</span></div>
                <div class="grid grid-cols-3 gap-2 sm:gap-2.5">
                    <div class="rounded-2xl bg-brand-50 p-2.5 sm:p-3"><div class="text-xs leading-tight font-bold text-ink-soft">Vendido hoje</div><div class="mt-1 font-display text-base font-extrabold whitespace-nowrap sm:text-[22px]">R$ 1.840</div></div>
                    <div class="rounded-2xl bg-accent-soft p-2.5 sm:p-3"><div class="text-xs leading-tight font-bold text-ink-soft">Na agenda</div><div class="mt-1 font-display text-base font-extrabold whitespace-nowrap sm:text-[22px]">12</div></div>
                    <div class="rounded-2xl bg-fundo p-2.5 sm:p-3"><div class="text-xs leading-tight font-bold text-ink-soft">A receber</div><div class="mt-1 font-display text-base font-extrabold whitespace-nowrap sm:text-[22px]">R$ 3,2 mil</div></div>
                </div>
                <div class="mt-3.5 flex h-[92px] items-end gap-2 rounded-2xl bg-fundo p-3">
                    @foreach([42, 58, 50, 72, 64, 90] as $i => $altura)
                        <span @class(['flex-1 rounded-t-md rounded-b-sm', 'bg-brand-200' => $i < 5, 'bg-brand-500' => $i === 5]) style="height: {{ $altura }}%"></span>
                    @endforeach
                </div>
                <div class="mt-3 grid gap-2">
                    @foreach([['09:00', 'Maria S.', 'Limpeza de pele', 'bg-accent'], ['10:30', 'João P.', 'Massagem relaxante', 'bg-brand-500'], ['14:00', 'Ana L.', 'Corte e escova', 'bg-amarelo-400']] as [$hora, $nome, $servico, $cor])
                        <div class="flex items-center gap-2.5 rounded-xl border border-linha px-3 py-2 text-sm">
                            <span class="block h-6 w-1 rounded {{ $cor }}"></span><b>{{ $hora }}</b>{{ $nome }}<span class="ml-auto hidden text-rotulo text-cinza sm:inline">{{ $servico }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="absolute -top-5 left-0 z-20 flex items-center gap-2.5 rounded-2xl bg-white px-3.5 py-2.5 text-sm font-bold shadow-xl shadow-noite/20 sm:-left-8">
            <span class="inline-flex h-8 w-8 items-center justify-center rounded-icone bg-accent-soft text-accent-700"><x-landing.icone nome="check" :tamanho="18" /></span>
            <span>Venda registrada<span class="block text-xs font-semibold text-cinza">R$ 180,00 · Pix</span></span>
        </div>
        <div class="absolute right-0 -bottom-5 z-20 flex items-center gap-2.5 rounded-2xl bg-white px-3.5 py-2.5 text-sm font-bold shadow-xl shadow-noite/20 sm:-right-5">
            <span class="inline-flex h-8 w-8 items-center justify-center rounded-icone bg-brand-50 text-brand-600"><x-landing.icone nome="caixa" :tamanho="18" /></span>
            <span>Caixa de hoje fechado<span class="block text-xs font-semibold text-cinza">Conferido às 19:02</span></span>
        </div>
    </div>
</section>
