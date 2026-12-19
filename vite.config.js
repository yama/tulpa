import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// Vite でビルドするのは CSS だけ（Livewire と同梱の Alpine.js はサーバから配信し、バンドルしない）。
// 生成物 public/build はコミットし、verify.sh の laravel-build が再ビルドとの一致を確かめる。
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css'],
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
