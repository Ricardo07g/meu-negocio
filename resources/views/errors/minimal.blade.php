{{--
    Layout das paginas de erro (404, 403, 419, 500...). Substitui o do Laravel, que era em
    ingles e sem saida: aqui o texto vem traduzido (lang/pt_BR.json) e ha sempre um botao para
    voltar — o publico inclui idosos, que nao reconhecem a barra de enderecos como caminho.
    Sem script (a CSP nao precisa de nonce aqui) e sem depender do tema.
--}}
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Titulo e mensagem usam a mesma frase traduzida; na aba, sem o ponto final. --}}
    <title>{{ rtrim(trim($__env->yieldContent('title')), '.') }} · {{ config('app.name') }}</title>
    <style>
        body { margin: 0; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f4f6; color: #283c50; }
        main { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; box-sizing: border-box; }
        .caixa { background: #fff; border-radius: 10px; padding: 40px 32px; max-width: 460px; width: 100%; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .codigo { font-size: 15px; font-weight: 700; color: #6b7885; letter-spacing: .05em; margin: 0 0 8px; }
        h1 { font-size: 24px; line-height: 1.3; margin: 0 0 28px; }
        a.botao { display: inline-block; min-height: 44px; box-sizing: border-box; padding: 12px 24px; border-radius: 6px; background: #3454d1; color: #fff; font-size: 16px; font-weight: 600; text-decoration: none; }
        a.botao:focus-visible { outline: 3px solid #93a8f4; outline-offset: 2px; }
    </style>
</head>
<body>
    <main>
        <div class="caixa">
            <p class="codigo">Erro @yield('code')</p>
            <h1>@yield('message')</h1>
            <a class="botao" href="{{ url('/dashboard') }}">Voltar ao início</a>
        </div>
    </main>
</body>
</html>
