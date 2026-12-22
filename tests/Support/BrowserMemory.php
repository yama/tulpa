<?php

namespace Tests\Support;

use Illuminate\Auth\AuthManager;

/**
 * ブラウザテスト（tests/Browser/）で、前の通信のログイン状態をメモリから捨てる（ExecPlan 007 U6 の RoleJourneyTest から ExecPlan 011 U9 で移した）。
 *
 * ブラウザの通信は、Pest がテストのプロセスの中で立てたサーバが受けるので、DB はテストのトランザクション（RefreshDatabase）を
 * そのまま見て、セッション（phpunit.xml の array）はプロセスのメモリの保存先に残る。ただし、認証のガードが覚えたユーザーと
 * セッションのオブジェクトの中身も次の通信へ持ち越されるので、画面を開く（リンクを押す・送信する・URL を開く）前に forget() で捨て、
 * ログインの状態がブラウザのクッキーで運ばれたセッションの保存先から読み直されるようにする（SessionClient と同じ考え方）
 */
final class BrowserMemory
{
    /**
     * 前の通信のログイン状態をメモリから捨てる。セッションの保存先は残す
     */
    public static function forget(): void
    {
        app(AuthManager::class)->forgetGuards();
        app('session.store')->flush();
    }
}
