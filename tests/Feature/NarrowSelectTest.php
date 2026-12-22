<?php

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\Support\NarrowSelect;

// 画面が表を全列で読まないことを見る検査（tests/Support/NarrowSelect.php）そのものが、見落とさず空振りしないこと
// （ExecPlan 011 U9。U8 の独立レビューの推奨）

uses(RefreshDatabase::class);

test('読まれるはずの表を渡さないと、問い合わせを走らせる前に例外になる', function () {
    $ran = false;

    // 外側も参照で捕まえる（矢印関数は値で捕まえるので、内側で変えても $ran に届かない）
    expect(function () use (&$ran) {
        NarrowSelect::assertNarrow(function () use (&$ran) {
            $ran = true;
        }, []);
    })->toThrow(InvalidArgumentException::class);
    expect($ran)->toBeFalse();
});

test('渡した表を読まないと落ちる', function () {
    expect(fn () => NarrowSelect::assertNarrow(fn () => DB::table('clients')->get(['id']), ['users']))
        ->toThrow(ExpectationFailedException::class, '表 users を読む問い合わせが無い');
});

test('select * と `表`.* で読むと落ち、列を名指しして読むと通る', function (Closure $send, bool $wide) {
    /** @var Closure(): Collection<int, User> $send */
    User::factory()->agent()->createOne();

    $check = fn () => NarrowSelect::assertNarrow($send, ['users']);

    if ($wide) {
        expect($check)->toThrow(ExpectationFailedException::class, '表 users を全列で読んだ');
    } else {
        expect($check())->toHaveCount(1);
    }
})->with([
    'select *' => [fn () => User::query()->get(), true],
    '`表`.*' => [fn () => User::query()->select('users.*')->get(), true],
    '* の後に列が続く' => [fn () => User::query()->selectRaw('*, 1 as extra')->get(), true],
    '列を名指し' => [fn () => User::query()->get(['id', 'name']), false],
    // 限界: 出さない列を名指しで足しても通る（クラスのコメント。表示のテストが守る）
    '出さない列を名指し' => [fn () => User::query()->get(['id', 'password']), false],
    'exists (select * …) は行の有無だけ' => [fn () => User::query()->whereExists(fn (Builder $query) => $query->from('users', 'u'))->get(['id']), false],
]);
