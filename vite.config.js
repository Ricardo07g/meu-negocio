import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/landing.css', 'resources/js/app.js', 'resources/js/calendar.js', 'resources/js/venda-create.js', 'resources/js/produto-imagens.js', 'resources/js/campo-imagem.js', 'resources/js/landing.js', 'resources/js/auditoria.js', 'resources/js/seguranca-configuracoes.js', 'resources/js/codigo-verificacao.js', 'resources/js/computador-autorizacao.js', 'resources/js/confirmar-identidade.js', 'resources/js/usuarios-ativo.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
