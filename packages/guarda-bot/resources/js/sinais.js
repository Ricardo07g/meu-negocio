/*!
 * GuardaBot - sinais do navegador.
 *
 * Servido pelo pacote (rota `guarda-bot.sinais`) e incluido pelo componente
 * <x-guarda-bot::sinais />. No envio de um formulario protegido (ou em
 * `window.GuardaBot.carga()`, para chamadas AJAX) monta uma carga pequena com:
 *
 * - prova de que o JavaScript rodou: SHA-256 (Web Crypto) do carimbo que o
 *   servidor emitiu, vinculado a sessao;
 * - bandeiras de ambiente: automacao declarada pelo proprio navegador,
 *   artefatos conhecidos de ferramentas de automacao, indicios de navegador sem
 *   interface e incoerencia entre o User-Agent e o que o navegador diz de si;
 * - resumo agregado da interacao: quantos eventos confiaveis (gerados pelo
 *   usuario, nao por script) houve e se o envio veio de um clique sintetico.
 *
 * Nunca coleta texto digitado, trajetoria do mouse nem dado pessoal. Nada aqui
 * impede ou atrasa o envio: qualquer falha deixa o formulario seguir e o
 * servidor decide com o que chegou. Todo sinal do navegador pode ser forjado
 * por quem controla o cliente: eles encarecem a automacao barata, nao provam
 * que ha um humano.
 */
(function () {
  'use strict';

  // Script incluido duas vezes na mesma pagina: a primeira copia ja cuida de tudo.
  // So conta a copia de verdade: um elemento com id `GuardaBot` tambem aparece
  // em `window.GuardaBot` e nao pode desligar o script.
  if (window.GuardaBot && typeof window.GuardaBot.carga === 'function') {
    return;
  }

  // `document.currentScript` so existe durante a execucao sincrona do topo do
  // script: a configuracao e lida aqui, antes de qualquer trabalho assincrono.
  const script = document.currentScript;
  const dados = (script && script.dataset) || {};
  const desafioDaPagina = dados.desafio || '';
  const campo = dados.campo || 'guarda_bot_s';
  const cabecalho = dados.cabecalho || 'X-Guarda-Bot';
  const campoTempo = dados.campoTempo || 'guarda_bot_t';

  // Janela em que um clique sintetico num formulario conta para o envio dele.
  const JANELA_DO_CLIQUE_MS = 2000;

  // Propriedades que ferramentas de automacao conhecidas deixam no `window`.
  const ARTEFATOS = [
    'callPhantom',
    '_phantom',
    '__nightmare',
    'domAutomation',
    'domAutomationController',
    '_selenium',
    '__selenium_unwrapped',
    '__webdriver_evaluate',
    '__driver_evaluate',
    '__fxdriver_unwrapped',
    '__playwright__binding__',
    '__pwInitScripts',
  ];

  const ouvinte = { capture: true, passive: true };

  // ---------------------------------------------------------------------
  // Interacao (so contagem e o ultimo clique por formulario)
  // ---------------------------------------------------------------------

  let confiaveis = 0;
  const ultimoClique = new WeakMap();

  ['keydown', 'pointerdown', 'touchstart', 'click', 'paste', 'input'].forEach(function (tipo) {
    document.addEventListener(tipo, function (evento) {
      if (evento.isTrusted) {
        confiaveis += 1;
      }
    }, ouvinte);
  });

  document.addEventListener('click', function (evento) {
    try {
      const form = formularioDe(evento.target);

      if (form) {
        ultimoClique.set(form, { confiavel: evento.isTrusted, em: performance.now() });
      }
    } catch (erro) {
      // Sem registro do clique: o envio segue com s = 0.
    }
  }, ouvinte);

  function formularioDe(alvo) {
    if (!alvo || alvo.nodeType !== 1) {
      return null;
    }

    return alvo.form instanceof HTMLFormElement ? alvo.form : alvo.closest('form');
  }

  function campoDoFormulario(form, nome) {
    const elementos = form.elements;

    for (let i = 0; i < elementos.length; i += 1) {
      if (elementos[i].name === nome) {
        return elementos[i];
      }
    }

    return null;
  }

  // ---------------------------------------------------------------------
  // Ambiente
  // ---------------------------------------------------------------------

  function bandeiras() {
    const lista = [];
    const agente = String(navigator.userAgent || '');
    const dadosDoAgente = navigator.userAgentData;

    // Automacao que o proprio navegador declara.
    if (navigator.webdriver === true) {
      lista.push('webdriver');
    }

    // Artefatos de ferramentas de automacao no `window` ou no `document`.
    const temArtefato = ARTEFATOS.some(function (nome) {
      return nome in window;
    }) || Object.keys(document).some(function (chave) {
      return chave.startsWith('$cdc_') || chave.startsWith('cdc_');
    });

    if (temArtefato) {
      lista.push('artefato');
    }

    // Navegador sem interface: marca no User-Agent ou janela sem dimensao.
    const marcas = dadosDoAgente && Array.isArray(dadosDoAgente.brands) ? dadosDoAgente.brands : [];
    const marcaHeadless = marcas.some(function (marca) {
      return Boolean(marca) && String(marca.brand).indexOf('HeadlessChrome') !== -1;
    });

    if (agente.indexOf('HeadlessChrome') !== -1 || marcaHeadless || (window.outerWidth === 0 && window.outerHeight === 0)) {
      lista.push('headless');
    }

    // Diz ser Chrome, em contexto seguro, mas nao expoe o que o Chrome expoe.
    if (agente.indexOf('Chrome/') !== -1 && window.isSecureContext && !dadosDoAgente) {
      lista.push('incoerente');
    }

    return lista;
  }

  // ---------------------------------------------------------------------
  // Prova de JavaScript (pre-calculada: o envio nao espera por ela)
  // ---------------------------------------------------------------------

  const provas = new Map();

  function hex(resumo) {
    return Array.from(new Uint8Array(resumo), function (byte) {
      return byte.toString(16).padStart(2, '0');
    }).join('');
  }

  function preparar(desafio) {
    if (typeof desafio !== 'string' || desafio === '' || provas.has(desafio)) {
      return;
    }

    // Vazia ate o calculo terminar; sem Web Crypto (contexto inseguro), fica vazia.
    provas.set(desafio, '');

    try {
      if (!window.crypto || !window.crypto.subtle) {
        return;
      }

      window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(desafio)).then(function (resumo) {
        provas.set(desafio, hex(resumo));
      }, function () {
        // Falha no calculo: a prova segue vazia.
      });
    } catch (erro) {
      // Idem.
    }
  }

  function prepararFormularios() {
    try {
      const campos = document.getElementsByName(campoTempo);

      for (let i = 0; i < campos.length; i += 1) {
        preparar(campos[i].value);
      }
    } catch (erro) {
      // Sem pre-calculo: a prova desse formulario segue vazia.
    }
  }

  // ---------------------------------------------------------------------
  // Carga: base64url (sem `=`) do JSON {v, d, p, a, i: {c, s}}
  // ---------------------------------------------------------------------

  function base64url(texto) {
    const bytes = new TextEncoder().encode(texto);
    let binario = '';

    for (let i = 0; i < bytes.length; i += 1) {
      binario += String.fromCharCode(bytes[i]);
    }

    return btoa(binario).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function carga(desafio, form) {
    const d = typeof desafio === 'string' ? desafio : '';
    const clique = form ? ultimoClique.get(form) : undefined;
    const sintetico = Boolean(clique) && !clique.confiavel && performance.now() - clique.em < JANELA_DO_CLIQUE_MS;

    return base64url(JSON.stringify({
      v: 1,
      d: d,
      p: provas.get(d) || '',
      a: bandeiras(),
      i: { c: confiaveis, s: sintetico ? 1 : 0 },
    }));
  }

  // Destino vazio = a propria pagina. URL invalida conta como de fora.
  function mesmaOrigem(destino) {
    try {
      return new URL(destino || '', window.location.href).origin === window.location.origin;
    } catch (erro) {
      return false;
    }
  }

  // ---------------------------------------------------------------------
  // Envio de formulario
  // ---------------------------------------------------------------------

  // Captura no `document`: roda antes dos ouvintes do proprio formulario e do
  // loading de botao do hospedeiro. Nunca cancela nem interrompe o evento.
  document.addEventListener('submit', function (evento) {
    try {
      const form = evento.target;

      if (!(form instanceof HTMLFormElement)) {
        return;
      }

      // Formulario com carimbo usa o proprio. Sem ele (telas da area logada),
      // usa o desafio da pagina, mas so em POST: num GET o campo iria para a URL.
      // O metodo vem dos atributos (nunca de `form.method`, que um controle
      // chamado `method` pode esconder) e o destino precisa ser da mesma origem.
      const carimbo = campoDoFormulario(form, campoTempo);
      const desafio = carimbo ? carimbo.value : desafioDaPagina;
      const enviador = evento.submitter;
      const metodo = String((enviador && enviador.getAttribute('formmethod')) || form.getAttribute('method') || 'get').toLowerCase();
      const destino = (enviador && enviador.getAttribute('formaction')) || form.getAttribute('action') || '';

      if (!mesmaOrigem(destino)) {
        return;
      }

      if (!carimbo && (!desafioDaPagina || metodo !== 'post')) {
        return;
      }

      let oculto = campoDoFormulario(form, campo);

      if (!oculto) {
        oculto = document.createElement('input');
        oculto.type = 'hidden';
        oculto.name = campo;
        form.appendChild(oculto);
      }

      oculto.value = carga(desafio, form);

      // Se a prova ainda nao estava pronta, fica para um reenvio.
      preparar(desafio);
    } catch (erro) {
      // Erro aqui nunca impede o envio: o servidor ve a falta da prova.
    }
  }, true);

  preparar(desafioDaPagina);

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', prepararFormularios);
  } else {
    prepararFormularios();
  }

  window.GuardaBot = Object.freeze({
    cabecalho: cabecalho,
    carga: function () {
      try {
        return carga(desafioDaPagina, null);
      } catch (erro) {
        return '';
      }
    },
  });
})();
