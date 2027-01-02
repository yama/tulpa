<?php

namespace Tests;

use App\Services\FirstOwnerPassphrase;
use App\Services\WebPushPrivateKey;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FirstOwnerFile;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 差戻しの通知の鍵は「無し」から始める。手元の .env に鍵があっても、結果が変わらないように（ExecPlan 037）
        config(['web_push' => ['public_key' => null, 'private_key' => new WebPushPrivateKey(null)]]);

        // エラーの知らせは、既定（オーナー宛て）から始める。手元の .env に宛先があっても、結果が変わらないように（ExecPlan 041）
        config(['failure_notice.address' => null]);

        // 偽の応答を決めていない HTTP は、外へ送らずに例外にする（同 U4）
        Http::preventStrayRequests();

        // 最初のオーナーを作る画面の合言葉は、開発環境のファイルに触らず、プロセスごとの一時の場所に置く（ExecPlan 043）
        app()->bind(FirstOwnerPassphrase::class, fn (): FirstOwnerPassphrase => new FirstOwnerPassphrase(FirstOwnerFile::directory()));
    }

    protected function tearDown(): void
    {
        FirstOwnerFile::clean();

        parent::tearDown();
    }
}
