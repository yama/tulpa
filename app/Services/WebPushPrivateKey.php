<?php

namespace App\Services;

use SensitiveParameter;

/**
 * .env に書かれた、プッシュ通知の秘密の鍵（ExecPlan 037 U1。access-control-and-roles.md「6.19」）。
 *
 * 秘密の鍵を出すのは、鍵を作るコマンドの端末だけ。設定に文字列で置くと config:show やダンプに出るので、包んで持つ
 */
final class WebPushPrivateKey
{
    public function __construct(#[SensitiveParameter] private readonly mixed $value) {}

    /**
     * 書かれた値。形は確かめていない（WebPushSettings が見る）
     */
    public function reveal(): mixed
    {
        return $this->value;
    }

    /**
     * 設定のキャッシュ（config:cache）から戻す
     *
     * @param  array{value: mixed}  $properties
     */
    public static function __set_state(#[SensitiveParameter] array $properties): self
    {
        return new self($properties['value']);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '（出さない）'];
    }
}
