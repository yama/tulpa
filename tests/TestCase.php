<?php

namespace Tests;

use App\Services\WebPushPrivateKey;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 差戻しの通知の鍵は「無し」から始める。手元の .env に鍵があっても、結果が変わらないように（ExecPlan 037）
        config(['web_push' => ['public_key' => null, 'private_key' => new WebPushPrivateKey(null)]]);
    }
}
