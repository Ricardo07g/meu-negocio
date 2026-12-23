// Interacoes leves da pagina inicial: sombra do cabecalho ao rolar, menu do celular, abas do
// "Por dentro" e entrada suave das secoes. Sem JS, tudo continua legivel: os quatro paineis do
// "Por dentro" aparecem um embaixo do outro e nenhuma secao fica escondida.

// A classe `js` e o que faz .mn-reveal comecar escondido. Ela nasce AQUI, e nao num script do <head>:
// se este arquivo nao carregar, nenhuma secao fica invisivel.
document.documentElement.classList.add('js');

function onReady(fn) {
    if (document.readyState !== 'loading') {
        fn();
    } else {
        document.addEventListener('DOMContentLoaded', fn);
    }
}

onReady(function () {
    // Sombra do cabecalho ao rolar
    const header = document.querySelector('[data-landing-header]');
    if (header) {
        const toggleShadow = () => header.classList.toggle('shadow-sm', window.scrollY > 8);
        toggleShadow();
        window.addEventListener('scroll', toggleShadow, { passive: true });
    }

    // Menu do celular
    const navToggle = document.querySelector('[data-nav-toggle]');
    const mobileNav = document.querySelector('[data-mobile-nav]');
    if (navToggle && mobileNav) {
        const abrir = (aberto) => {
            mobileNav.classList.toggle('hidden', !aberto);
            navToggle.setAttribute('aria-expanded', aberto ? 'true' : 'false');
        };
        navToggle.addEventListener('click', () => abrir(mobileNav.classList.contains('hidden')));
        mobileNav.querySelectorAll('a').forEach((a) => a.addEventListener('click', () => abrir(false)));
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && !mobileNav.classList.contains('hidden')) {
                abrir(false);
                navToggle.focus();
            }
        });
    }

    // Abas do "Por dentro" (padrao WAI-ARIA: clique, setas, Home/End)
    document.querySelectorAll('[data-abas]').forEach((grupo) => {
        const lista = grupo.querySelector('[data-abas-lista]');
        const abas = [...grupo.querySelectorAll('[role="tab"]')];
        if (!lista || !abas.length) return;

        const paineis = abas.map((aba) => document.getElementById(aba.getAttribute('aria-controls')));
        const escolher = (indice, focar) => {
            abas.forEach((aba, i) => {
                const atual = i === indice;
                aba.setAttribute('aria-selected', atual ? 'true' : 'false');
                aba.tabIndex = atual ? 0 : -1;
                if (paineis[i]) paineis[i].hidden = !atual;
            });
            if (focar) abas[indice].focus();
        };

        lista.hidden = false;
        escolher(Math.max(0, abas.findIndex((a) => a.getAttribute('aria-selected') === 'true')), false);

        abas.forEach((aba, i) => {
            aba.addEventListener('click', () => escolher(i, false));
            aba.addEventListener('keydown', (e) => {
                const destino = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: abas.length - 1 }[e.key];
                if (destino === undefined) return;
                e.preventDefault();
                escolher((destino + abas.length) % abas.length, true);
            });
        });
    });

    // Entrada suave ao rolar (a classe `js` no <html> e o que faz .mn-reveal comecar escondido)
    const reveals = document.querySelectorAll('.mn-reveal');
    if (reveals.length && 'IntersectionObserver' in window) {
        const io = new IntersectionObserver(
            (entries) => {
                entries.forEach((entry) => {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('is-visible');
                        io.unobserve(entry.target);
                    }
                });
            },
            { rootMargin: '0px 0px -10% 0px', threshold: 0.08 }
        );
        reveals.forEach((el) => io.observe(el));
    } else {
        reveals.forEach((el) => el.classList.add('is-visible'));
    }
});
