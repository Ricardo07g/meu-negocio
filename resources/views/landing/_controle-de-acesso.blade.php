{{--
    6.7 Controle de acesso. Fala do CONTROLE do administrador (quem entra, de onde, o que ve), nunca
    dos dados guardados nem dos detalhes das defesas (regra das paginas publicas).
--}}
<section id="controle-de-acesso" class="mx-auto max-w-6xl px-5 pb-20 sm:pb-24">
    <div class="mn-bloco-noite grid items-center gap-12 rounded-destaque px-6 py-12 text-white sm:px-14 sm:py-16 lg:grid-cols-[1.25fr_1fr]">
        <div>
            <span class="mn-rotulo text-no-azul-suave">Controle de acesso</span>
            <h2 class="mn-titulo-secao">Você decide quem entra e o que cada pessoa vê</h2>
            <p class="text-lg text-no-azul">O administrador da conta escolhe quem acessa, de qual computador e com quais permissões. Quem saiu da equipe perde o acesso num clique, e tudo o que muda fica registrado com o nome de quem fez.</p>
            <ul class="mt-8 grid gap-3.5 sm:grid-cols-2">
                @foreach([
                    'perfis' => 'Perfis de acesso: cada pessoa vê só o que precisa',
                    'celular' => 'Código do celular para entrar',
                    'monitor' => 'Só computadores que você autorizou',
                    'desligar' => 'Desligar o acesso de alguém num clique',
                    'escudo' => 'Confirmação antes de mexer em usuários e permissões',
                    'historico' => 'Histórico de quem alterou o quê',
                ] as $icone => $item)
                    <li class="flex items-start gap-3 rounded-2xl border border-white/10 bg-white/5 p-3.5 text-leitura font-semibold">
                        <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-icone bg-brand-300/20 text-brand-200"><x-landing.icone :nome="$icone" :tamanho="18" /></span>{{ $item }}
                    </li>
                @endforeach
            </ul>
        </div>

        {{-- Ilustracao da tela de Configuracoes (os estados sao exemplo). --}}
        <div class="rounded-3xl bg-white p-6 text-ink shadow-2xl shadow-black/40" aria-hidden="true">
            <div class="text-sm font-bold text-cinza">Configurações de acesso da sua conta</div>
            <ul class="mt-3.5 grid gap-2.5 text-leitura font-semibold">
                @foreach([['Código do celular para entrar', 'Ligado'], ['Só computadores autorizados', 'Ligado'], ['Confirmar antes de mexer em usuários', 'Ligado'], ['Troca de senha a cada 90 dias', 'Sugerido']] as [$item, $estado])
                    <li class="flex items-center justify-between gap-3">{{ $item }}
                        <span @class(['shrink-0 rounded-full px-2.5 py-0.5 text-rotulo font-extrabold', 'bg-accent-soft text-accent-700' => $estado === 'Ligado', 'bg-amarelo-50 text-amarelo-700' => $estado !== 'Ligado'])>{{ $estado }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4.5 flex items-center gap-3 border-t border-linha pt-4">
                <div class="h-3 flex-1 overflow-hidden rounded-full bg-fundo"><span class="block h-full w-[90%] rounded-full bg-gradient-to-r from-accent to-accent/60"></span></div>
                <span class="text-sm font-bold text-ink-soft">Nota 90 de 100</span>
            </div>
        </div>
    </div>
</section>
