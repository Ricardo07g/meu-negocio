{{-- 6.10 Chamada final. --}}
<section class="mx-auto max-w-6xl px-5 pb-16">
    <div class="mn-degrade relative overflow-hidden rounded-destaque px-6 py-14 text-center text-white sm:px-16 sm:py-16">
        <span class="pointer-events-none absolute -bottom-40 -left-28 h-[340px] w-[340px] rounded-full bg-accent/40 blur-[50px]" aria-hidden="true"></span>
        <h2 class="relative mb-3 font-display text-[32px] leading-tight font-extrabold sm:text-[44px]">Pronto para organizar seu negócio?</h2>
        <p class="relative mb-8 text-lg text-no-azul">Crie sua conta e comece a usar agora. Sem cartão, sem instalação.</p>
        <div class="relative flex flex-col justify-center gap-3 sm:flex-row">
            <a href="{{ route('registrar') }}" class="mn-pilula h-botao bg-white px-8 text-destaque text-brand-700 hover:bg-brand-50">Criar conta grátis</a>
            <a href="{{ route('login') }}" class="mn-pilula h-botao border-[1.5px] border-white/60 px-8 text-destaque text-white hover:bg-white/10">Entrar</a>
        </div>
    </div>
</section>
