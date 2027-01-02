<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\FirstOwnerBusyException;
use App\Exceptions\FirstOwnerExistsException;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 最初のオーナーに関わる操作（オーナーを作る・合言葉のファイルを置く）を、全体で1つずつ進める（ExecPlan 043。access-control-and-roles.md「6.24」）
 *
 * - DB の名前付きロック（GET_LOCK）を、確定の後まで持つ。行のロックは、空の表ではデッドロックになる
 * - ロックはトランザクションの最初の文で取る。先に表を読むと、順番が来た後の見直しが、待つ前の状態を見る
 * - トランザクションの中から呼ばない（確定の前にロックが外れる）
 */
final class FirstOwnerTurn
{
    public const BUSY = '最初のオーナーを作る処理が、ほかで進んでいます。少し待ってから、もう一度試してください。';

    public const EXISTS = 'オーナーは既にいます。このコマンドは最初のオーナーを作るときだけ使えます。';

    /** 順番を待つ上限。待つあいだワーカーと DB の接続を占めるので短くする */
    private const WAIT_SECONDS = 3;

    public static function ownerExists(): bool
    {
        return User::query()->where('role', UserRole::Owner)->exists();
    }

    /**
     * 順番を待ち、オーナーがいないことを見直してから $run を行う
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @param  (Closure(): void)|null  $whenCommitted  確定の後、次の順番へ渡す前に行うこと
     * @return T
     *
     * @throws FirstOwnerBusyException
     * @throws FirstOwnerExistsException
     * @throws Throwable $run の例外
     */
    public static function take(Closure $run, ?Closure $whenCommitted = null): mixed
    {
        $isLocked = false;
        try {
            $result = DB::transaction(function () use ($run, &$isLocked): mixed {
                // 数を文字列で返す DB の構成もある
                $isLocked = in_array(DB::scalar('select get_lock(?, ?)', [self::mutexName(), self::WAIT_SECONDS]), [1, '1'], true);
                if (! $isLocked) {
                    throw FirstOwnerBusyException::withMessages(['owner' => self::BUSY]);
                }
                if (self::ownerExists()) {
                    throw FirstOwnerExistsException::withMessages(['owner' => self::EXISTS]);
                }

                return $run();
            });
            if ($whenCommitted !== null) {
                $whenCommitted();
            }

            return $result;
        } finally {
            if ($isLocked) {
                // 外せないのは接続が切れたときで、ロックも残らない（RegisterEngineerLead と同じ）
                rescue(fn () => DB::scalar('select release_lock(?)', [self::mutexName()], useReadPdo: false));
            }
        }
    }

    /**
     * ロックの名前。DB のサーバー全体で共通なので、DB の名前を混ぜる（64文字まで）
     */
    public static function mutexName(): string
    {
        return 'first-owner|'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 40);
    }
}
