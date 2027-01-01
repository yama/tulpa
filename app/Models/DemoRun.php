<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

// デモ中かの印（access-control-and-roles.md「6.21」。ExecPlan 040 U1）。1行だけで、行があればデモ中。始める処理（StartDemo）だけが作り、作った後は変えず、
// リセット（ResetDemo）が行ごと消す。一括代入できる列を持たない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property array<string, int> $initial_counts 始めた直後の、表ごとの件数（DemoTables::counts() の形）
 * @property Carbon $started_at
 */
#[Fillable([])]
class DemoRun extends Model
{
    /** ただ1つの行の番号。主キーなので、2つ目は入らない */
    public const ONLY_ID = 1;

    public $incrementing = false;

    /** 日時は started_at だけを持つ */
    public $timestamps = false;

    /**
     * 画面に出した件数の目印。始めた回か、件数のどれか1つでも違えば、別の値になる。リセットは、これが今の値と同じときだけ消す
     *
     * @param  array<string, int>  $counts  DemoTables::counts() の値
     */
    public function seenKey(array $counts): string
    {
        return hash('sha256', json_encode([$this->run_key, $counts], JSON_THROW_ON_ERROR));
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_user_id' => 'integer',
            'initial_counts' => 'array',
            'started_at' => 'datetime',
        ];
    }
}
