<?php

namespace Tests\Support;

use App\Services\EngineerRegistrationSettings;

/**
 * エンジニアの登録フォームのテストの、設定と入力の例の値（ExecPlan 028 の受け入れ条件の「例の値」）
 */
final class RegistrationForm
{
    /** access-control-and-roles.md「6.10」の「利用目的の文」の例を写したもの。実装の定数から作らない */
    public const PURPOSE_TEXT = '入力された情報と添付されたファイルは、見本エージェントが、案件の紹介、面談の日程の連絡、エンジニアとしての登録の手続きのために使います。くわしくはプライバシーポリシー（https://example.com/privacy）を見てください。問い合わせ先:contact@example.com';

    /** 設定の環境変数（config/engineer_registration.php の順） */
    public const ENV = ['ENGINEER_REGISTRATION_ENABLED', 'ENGINEER_REGISTRATION_COMPANY_NAME', 'ENGINEER_REGISTRATION_PRIVACY_POLICY_URL', 'ENGINEER_REGISTRATION_CONTACT'];

    /** 新規登録の通知の宛先の環境変数（ExecPlan 033 U1）。フォームを開くのには要らない */
    public const NOTICE_ENV = 'ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS';

    /**
     * 設定を入れる。省いた値は、開ける状態の例の値
     *
     * @param  array<string, mixed>  $values
     */
    public static function config(array $values = []): void
    {
        config(['engineer_registration' => [
            'enabled' => true,
            'company_name' => '見本エージェント',
            'privacy_policy_url' => 'https://example.com/privacy',
            'contact' => 'contact@example.com',
            'notification_address' => null,
            ...$values,
        ]]);
    }

    /**
     * 環境変数だけを入れた状態で、config/engineer_registration.php を読み直して反映する。null は、キーが無い状態
     *
     * @param  array<string, string|null>  $values
     */
    public static function env(array $values): void
    {
        $saved = [];
        foreach ([...self::ENV, self::NOTICE_ENV] as $key) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
            if (isset($values[$key])) {
                $_ENV[$key] = $_SERVER[$key] = $values[$key];
            }
        }

        try {
            config(['engineer_registration' => require config_path('engineer_registration.php')]);
        } finally {
            foreach ($saved as $key => [$process, $env, $server]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if ($process !== false) {
                    putenv("{$key}={$process}");
                }
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }

    /**
     * 例の値を全部入れ、同意の印を付けた送信。渡した値で置き換える（null は、欄が無い状態）
     *
     * @param  array<string, string|list<string>|null>  $values
     * @return array<string, string|list<string>>
     */
    public static function input(array $values = []): array
    {
        return array_filter([
            'name' => '山田 花子',
            'email' => 'hanako@example.com',
            'residence' => '東京都',
            'years_of_experience' => '8',
            'skills' => 'PHP、Laravel',
            'desired_work_style' => '週4日・リモート',
            'profile_text' => '3月から参加できます',
            'consent' => '1',
            'entry_check' => '',
            'purpose_key' => app(EngineerRegistrationSettings::class)->purposeKey(),
            ...$values,
        ], fn (mixed $value): bool => $value !== null);
    }
}
