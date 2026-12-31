<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * エンジニアの登録フォームの設定の状態（ExecPlan 028。access-control-and-roles.md「6.10」）。
 * config/engineer_registration.php と APP_URL を読み、開いているか・開けない理由・利用目的の文・フォームの URL を返す
 */
final class EngineerRegistrationSettings
{
    /** 利用目的の文の、使い道の部分。面談の補足を書く画面（ExecPlan 034 U3、036 U2）も同じものを示す */
    public const USES = '案件の紹介、面談の日程の連絡、エンジニアとしての登録の手続き';

    /** 利用目的の文。正本は access-control-and-roles.md「6.10」の「利用目的の文」で、変えるときは先にそちらを決める */
    private const PURPOSE = '入力された情報と添付されたファイルは、（会社名）が、'.self::USES.'のために使います。くわしくはプライバシーポリシー（URL）を見てください。問い合わせ先:（問い合わせ先）';

    private const COMPANY_MISSING = '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。';

    private const CONTACT_MISSING = '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。';

    /**
     * フォームを公開しているか
     */
    public function isOpen(): bool
    {
        return ! $this->isSwitchedOff() && $this->problems() === [];
    }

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

        $problems = $this->disclosureProblems();

        // 氏名や連絡先を、暗号化しない通信で送らせない。要求が HTTPS で届いたかは、プロキシの後ろでは分からないので見ない
        if (app()->isProduction() && ! str_starts_with(config()->string('app.url'), 'https://')) {
            $problems[] = 'このサイトの URL（APP_URL）が https:// で始まっていません。';
        }

        return $problems;
    }

    /**
     * 利用目的を示すのに要る値（会社名・プライバシーポリシーの URL・問い合わせ先）の、足りない所と違う所（無ければ空）。
     * フォームを閉じているかによらず見る。面談の補足を書くリンク（ExecPlan 036 U2）も使う
     *
     * @return list<string>
     */
    public function disclosureProblems(): array
    {
        $problems = [];
        if ($this->text('company_name') === '') {
            $problems[] = self::COMPANY_MISSING;
        }

        $url = $this->text('privacy_policy_url');
        if ($url === '') {
            $problems[] = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）がありません。';
        } elseif (! Str::isUrl($url, ['https', 'http'])) {
            $problems[] = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）の形が違います。https:// か http:// で始まる URL にします。';
        }

        if ($this->text('contact') === '') {
            $problems[] = self::CONTACT_MISSING;
        }

        return $problems;
    }

    /**
     * 本人へのメールに書く会社名と問い合わせ先の、足りないもの（無ければ空）。フォームを閉じていても見る（ExecPlan 038 U3）
     *
     * @return list<string>
     */
    public function senderProblems(): array
    {
        return array_values(array_filter([
            $this->companyName() === '' ? self::COMPANY_MISSING : null,
            $this->contact() === '' ? self::CONTACT_MISSING : null,
        ]));
    }

    public function companyName(): string
    {
        return $this->text('company_name');
    }

    public function privacyPolicyUrl(): string
    {
        return $this->text('privacy_policy_url');
    }

    public function contact(): string
    {
        return $this->text('contact');
    }

    /**
     * 画面に示し、見込みエンジニアにも残す利用目的の文
     */
    public function purposeText(): string
    {
        // strtr は、置き換えた後の値を読み直さない（会社名に「（URL）」とあっても、そのまま出る）
        return strtr(self::PURPOSE, [
            '（会社名）' => $this->companyName(),
            '（URL）' => "（{$this->privacyPolicyUrl()}）",
            '（問い合わせ先）' => $this->contact(),
        ]);
    }

    /**
     * 画面に示した文を表す文字列。画面を開いた後に文が変わったかを、送信のときに見る
     */
    public function purposeKey(): string
    {
        return hash('sha256', $this->purposeText());
    }

    /**
     * 登録フォームの画面の URL。本番では APP_URL から作り、必ず https:// にする（HTTP で開かれても、値を平文で送らせない。要求の
     * Host と X-Forwarded-Host にも左右されない）。本番以外では、開いている URL のまま
     */
    public function url(string $route): string
    {
        return app()->isProduction()
            ? rtrim(config()->string('app.url'), '/').route($route, absolute: false)
            : route($route);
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
