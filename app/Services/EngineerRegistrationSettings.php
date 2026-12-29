<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * エンジニアの登録フォームの設定の状態（ExecPlan 028 U1。access-control-and-roles.md「6.10」）。
 * config/engineer_registration.php と APP_URL を読み、開けない理由を返す
 */
final class EngineerRegistrationSettings
{
    /**
     * 導入者がフォームを閉じているか（切り替えが無い・空・false）。閉じる意図の値でないもの（誤記など）は problems() が返す
     */
    public function isSwitchedOff(): bool
    {
        return in_array(config('engineer_registration.enabled'), [null, '', false], true);
    }

    /**
     * 設定の足りない所と違う所（無ければ空）。閉じているときは、ほかの設定を見ずに空を返す
     *
     * @return list<string>
     */
    public function problems(): array
    {
        if ($this->isSwitchedOff()) {
            return [];
        }

        if (config('engineer_registration.enabled') !== true) {
            return ['切り替え（ENGINEER_REGISTRATION_ENABLED）の値が違います。開けるときは true、閉じておくときは false にします。'];
        }

        $problems = [];
        if ($this->text('company_name') === '') {
            $problems[] = '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。';
        }

        $url = $this->text('privacy_policy_url');
        if ($url === '') {
            $problems[] = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）がありません。';
        } elseif (! Str::isUrl($url, ['https', 'http'])) {
            $problems[] = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）の形が違います。https:// か http:// で始まる URL にします。';
        }

        if ($this->text('contact') === '') {
            $problems[] = '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。';
        }

        // 氏名や連絡先を、暗号化しない通信で送らせない。要求が HTTPS で届いたかは、プロキシの後ろでは分からないので見ない
        if (app()->isProduction() && ! str_starts_with(config()->string('app.url'), 'https://')) {
            $problems[] = 'このサイトの URL（APP_URL）が https:// で始まっていません。';
        }

        return $problems;
    }

    /**
     * 文の設定の値（前後の空白を除く。無ければ空文字）
     */
    private function text(string $key): string
    {
        $value = config("engineer_registration.{$key}");

        return is_string($value) ? Str::trim($value) : '';
    }
}
