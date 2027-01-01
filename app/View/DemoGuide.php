<?php

namespace App\View;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Demo\DemoSample;

/**
 * デモの画面の「ほかの立場で見る」に並べる3人（ExecPlan 040 U2。access-control-and-roles.md「6.21」）。サンプルの人を、メールアドレスとロールの両方で探す。
 * 読むだけで、パスワードもリンクも作らない。見つからなければ、ほかの人を代わりに出さない
 */
final readonly class DemoGuide
{
    /** 見どころ（App\Services\Demo のサンプルの中身に合わせる） */
    private const HIGHLIGHTS = [
        [UserRole::Agent, 'agent', 'クライアント・案件・契約・エンジニアを、オーナーと同じように見て、登録できます。担当の見込みエンジニアが5人います。エージェントの招待など、オーナーだけの操作はできません。'],
        [UserRole::Engineer, 'engineer', '今の契約が2件あります。自分の契約だけを見て、稼働を記録します。クライアントとの契約の単価は見えません。'],
        [UserRole::ClientContact, 'client', '今の契約が5件ある会社の担当者です。自社に届いた稼働報告だけを見ます。契約の単価や、社内のメモは見えません。'],
    ];

    /**
     * @param  User|null  $user  見つからなければ null
     */
    private function __construct(public UserRole $role, public ?User $user, public string $highlight) {}

    /**
     * @return list<self> エージェント・エンジニア・クライアント担当者の順
     */
    public static function all(): array
    {
        return array_map(fn (array $guide): self => new self(
            $guide[0],
            User::query()->where('email', DemoSample::email($guide[1], 1))->where('role', $guide[0])->first(['id', 'name', 'email']),
            $guide[2],
        ), self::HIGHLIGHTS);
    }
}
