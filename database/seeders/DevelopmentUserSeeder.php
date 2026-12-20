<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * 開発・テスト用に、4ロールのユーザーを1人ずつ作る（ExecPlan 007 U5）。
 *
 * メールアドレスとパスワードは docs/setup/development.md「開発用のユーザー」に書き、テストが一致を確かめる。
 * local・testing 以外の環境では、何も作る前に例外で止まる（本番の最初のオーナーは tulpa:create-owner で作る）。
 * 何度実行しても4人のまま（メールアドレスで探し、あれば上書きする）。
 */
class DevelopmentUserSeeder extends DevelopmentSeeder
{
    /**
     * 4人に共通のパスワード
     */
    public const PASSWORD = 'password';

    /**
     * メールアドレス（予約ドメイン .test）とロール
     */
    public const USERS = [
        'owner@tulpa.test' => UserRole::Owner,
        'agent@tulpa.test' => UserRole::Agent,
        'engineer@tulpa.test' => UserRole::Engineer,
        'client@tulpa.test' => UserRole::ClientContact,
    ];

    /**
     * 4ロールのユーザーを作る
     */
    public function run(): void
    {
        $this->ensureDevelopmentEnvironment('開発用のユーザー');

        $password = Hash::make(self::PASSWORD);

        foreach (self::USERS as $email => $role) {
            $user = User::query()->firstOrNew(['email' => $email]);
            $user->name = '開発用の'.$role->label();
            // role は一括代入の対象にしないので、属性へ直接代入する
            $user->role = $role;
            $user->password = $password;
            $user->email_verified_at = now();
            $user->save();
        }
    }
}
