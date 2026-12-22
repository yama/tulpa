<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 画面を開く間の問い合わせが、表の全列を読んでいないこと（select * と `表`.*）を確かめる（ExecPlan 011 U8。U7 の独立レビューの推奨）。
 *
 * 厳格な Eloquent の設定は、取り出していない列を「読む」と例外にするが、取り出す列の絞り込みが外れて全列を読む（users の password、
 * projects の単価レンジ、clients の社内用メモなど）ことには気づかない。Pest のテストの中からだけ呼べる。
 *
 * 限界: 見つけるのは select * と `表`.* だけ。出さない列を名指しで select に足した問い合わせ（例: select `id`, `rate_min` from `projects`）は
 * 通る。その場合は、画面にその値が出ないことを見る表示のテスト（assertDontSee など）が守る。ほかに次も見落とす（Eloquent の
 * 通常の問い合わせは出さない形）: 選ぶ列の並びに括弧（関数・サブクエリ）がある * （selectRaw('*, coalesce(…)')）、join した表への
 * 修飾なしの *（select * from a join `users` … の users）、別名付きの 別名.*（from `users` as u の u.*）
 */
final class NarrowSelect
{
    /** 全列を読むと困る表。読まれなくてもよいが、読まれたら絞り込みを確かめる */
    public const WATCHED_TABLES = ['users', 'projects', 'clients', 'contracts'];

    /**
     * $send を実行し、その間の問い合わせで、$read の表がそれぞれ1回以上読まれ、WATCHED_TABLES と $read の表が全列で読まれていないことを確かめる。
     * $read は、確かめが空振りしない（その画面がその表を本当に読む）ことの確かめで、1つ以上渡す（空なら InvalidArgumentException）。
     * $send の戻り値を返す
     *
     * @template T
     *
     * @param  Closure(): T  $send
     * @param  list<string>  $read
     * @return T
     *
     * @throws InvalidArgumentException $read が空
     */
    public static function assertNarrow(Closure $send, array $read): mixed
    {
        // $read が空だと、画面が監視の表を1回も読まなくても通る（確かめ全体が空振りする）。呼び方の誤りなので、画面を開く前に止める
        if ($read === []) {
            throw new InvalidArgumentException('NarrowSelect::assertNarrow() の $read が空（読まれるはずの表を1つ以上渡す）');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $send();
        } finally {
            DB::disableQueryLog();
        }
        $queries = array_map(fn (array $query): string => (string) $query['query'], DB::getQueryLog());
        DB::flushQueryLog();

        foreach ($read as $table) {
            expect(self::reading($queries, $table))->not->toBe([], "表 {$table} を読む問い合わせが無い（確かめが空振りする）");
        }
        foreach (array_unique([...self::WATCHED_TABLES, ...$read]) as $table) {
            expect(array_values(array_filter(self::reading($queries, $table), fn (string $sql): bool => self::isWide($sql, $table))))
                ->toBe([], "表 {$table} を全列で読んだ");
        }

        return $result;
    }

    /**
     * その表を読む問い合わせ（from か join にその表がある select）
     *
     * @param  list<string>  $queries
     * @return list<string>
     */
    private static function reading(array $queries, string $table): array
    {
        $pattern = '/\b(from|join)\s+`'.preg_quote($table, '/').'`/i';

        return array_values(array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select')
            && preg_match($pattern, $sql) === 1));
    }

    /**
     * その表を全列で読むか。exists (select * …) は行の有無だけを見て列を返さないので除く
     */
    private static function isWide(string $sql, string $table): bool
    {
        $sql = (string) preg_replace('/exists\s*\(\s*select\s+\*/i', 'exists (select 1', $sql);
        $quoted = preg_quote($table, '/');

        // 選ぶ列の並びに、ひとつだけの * がある（select *, 1 as extra のように後ろに列が続く形も含める。括弧の中は見ない）
        return preg_match('/select\s+(?:distinct\s+)?(?:[^()]*?,\s*)?\*\s*(?:,[^()]*?)?\s*from\s+`'.$quoted.'`/i', $sql) === 1
            || preg_match('/`'.$quoted.'`\.\*/', $sql) === 1;
    }
}
