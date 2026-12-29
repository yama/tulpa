<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * スマホのホーム画面に追加するためのアプリの情報（ウェブアプリマニフェスト。ui-and-screen-design.md「5.4」。ExecPlan 027 U1）。
 *
 * - ログインしていなくても開けるので、導入先ごとに変わる値はアプリの名前だけにする。利用者や業務の情報を入れない
 * - URL はマニフェストの URL からの相対で書く。サブディレクトリに置いても、HTTPS をプロキシが終端しても、開く先が狂わない
 * - start_url は公開した後に変えない（端末が別のアプリと見なすことがある）。id は省く（start_url と同じになる）
 */
final class WebAppManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $name = config()->string('app.name');

        return response()->json([
            'name' => $name,
            'short_name' => $name,
            'lang' => 'ja',
            'start_url' => './',
            'scope' => './',
            'display' => 'standalone',
            'icons' => [
                ['src' => 'app-icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => 'app-icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => 'app-icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], headers: ['Content-Type' => 'application/manifest+json'], options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
