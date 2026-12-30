<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

/**
 * Policy の判定を、応答の番号で見る（ExecPlan 009 U3・010 U4）。
 *
 * 403 と 404 は can() では見分けられないので、ルートで使うときと同じ形で Gate::authorize() を呼ぶ、テストの中だけの
 * ルートを足し、ユーザーでログインして開く。Pest のテストの中からだけ呼べる
 */
final class PolicyProbe
{
    /**
     * ユーザーでログインし、操作を Gate::authorize() に通したときの応答の番号
     *
     * @param  Model|class-string<Model>|array{class-string<Model>, mixed}  $target  Policy が値も受け取るなら、クラス名と値の組
     */
    public static function status(User $user, string $ability, Model|string|array $target): int
    {
        Route::get('/policy-probe', function () use ($ability, $target): string {
            Gate::authorize($ability, $target);

            return 'ok';
        })->middleware('web');

        return actingAs($user)->get('/policy-probe')->getStatusCode();
    }
}
