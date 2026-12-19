{{-- O painel de detalhe da acao clicada: terceira coluna na tela larga (>= 1400px) e gaveta
     pela direita abaixo disso (`offcanvas-xxl`). Nasce vazio: o JS da tela copia para
     `data-painel-conteudo` o cabecalho e o `.aud-detalhe` da linha escolhida (HTML ja renderizado
     e escapado pelo servidor). Sem JS, o detalhe abre na propria linha (<details>). --}}
<aside id="aud-painel" class="offcanvas-xxl offcanvas-end aud-painel" tabindex="-1" aria-labelledby="aud-painel-titulo">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title" id="aud-painel-titulo">Detalhe da ação</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#aud-painel" aria-label="Fechar"></button>
    </div>
    <div class="offcanvas-body">
        <div class="card mb-0 w-100 aud-cartao">
            <div class="card-body" data-painel-conteudo>
                <div class="aud-painel-vazio">
                    <i class="feather-mouse-pointer" aria-hidden="true"></i>
                    Clique numa ação para ver o que mudou e de onde veio.
                </div>
            </div>
        </div>
    </div>
</aside>
