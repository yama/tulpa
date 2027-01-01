<?php

namespace App\Actions;

use App\Exceptions\DemoNotStartedException;
use App\Models\DemoRun;
use App\Models\User;
use App\Services\Demo\DemoSample;
use App\Services\Demo\SampleFiles;
use App\Services\DemoMode;
use App\Services\DemoTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * デモを始める（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。サンプルのデータと、デモ中の印を、1つのトランザクションで入れる。
 * 行ってよい人かは、呼ぶ側が先に確かめる（DemoRunPolicy::create）
 *
 * - 始められるのは、ユーザーがオーナー1人だけで、DemoTables::EMPTIED の表がどれも空のときだけ
 * - 登録フォームの送信（RegisterEngineerLead）と同じ名前付きロックを、確定の後まで持つ。始める処理どうしと、本物の登録とを、1つずつ進めるため
 * - ほかの画面からの保存（クライアントの登録など）は、このロックを通らない。確定の直前に、ロックを付けた読み取りで件数を数え直し、入れた数と違えば
 *   全部戻す。数えた後に来た保存は、確定まで待たされ、デモの間に入れたものになる
 * - トランザクションの中から呼ばない（確定の前にロックが外れ、読み取りの時点もロックの前に決まりうる）
 */
final class StartDemo
{
    public const RUNNING = 'デモは、もう始まっています。今の操作では、何も変えていません。';

    public const BUSY = 'エンジニアの登録か、デモを始める処理が、ほかで進んでいます。デモは始めていません。少し待って、画面を開き直してください。';

    public const INTERRUPTED = '始めている間に、ほかの画面から登録されたものがあるので、デモを始めるのをやめました。登録されたものは、そのまま残っています。';

    /** 確定（COMMIT）の所で失敗した。DB の側では確定していることがある */
    public const UNCERTAIN = 'デモを始められたかを確かめられませんでした。画面を開き直して確かめてください。上に「デモ中」と出ていれば、始まっています。出ていなければ、もう一度始めてください。';

    public const FAILED = 'デモを始められませんでした。データは、始める前のままです。もう一度押しても同じときは、Tulpa を設置した人に、ログを確かめてもらってください。';

    /** 順番を待つ上限。2回押されたときに、先の1回が終わるのを待って、始まっていることを伝えられる長さ */
    private const MUTEX_WAIT_SECONDS = 20;

    public function __construct(private readonly DemoMode $mode, private readonly DemoSample $sample) {}

    /**
     * @throws DemoNotStartedException
     */
    public function handle(User $owner): void
    {
        $isLocked = $isWritten = false;
        $files = new SampleFiles;
        try {
            DB::transaction(function () use ($owner, $files, &$isLocked, &$isWritten): void {
                // 数を文字列で返す DB の構成もある
                $isLocked = in_array(DB::scalar('select get_lock(?, ?)', [RegisterEngineerLead::mutexName(), self::MUTEX_WAIT_SECONDS]), [1, '1'], true);
                if (! $isLocked) {
                    throw new DemoNotStartedException(self::BUSY);
                }
                $this->start($owner, $files);
                $isWritten = true;
            });
        } catch (DemoNotStartedException $exception) {
            $files->discard();

            throw $exception;
        } catch (Throwable $exception) {
            if (! $isWritten) {
                $files->discard();
            }
            DemoFailure::log($isWritten ? 'デモを始める処理の確定に失敗した。確定しているかは、画面を開いて確かめる' : 'デモを始められなかった', $exception);
            if ($isWritten) {
                // DB の側では確定していることがあるので消さず、場所だけを残す（RegisterEngineerLead と同じ）
                rescue(fn () => Log::error('デモを始める処理の確定に失敗した。このファイルを指す行が無ければ、ファイルは消してよい', ['paths' => $files->paths()]), report: false);
            }

            throw new DemoNotStartedException($isWritten ? self::UNCERTAIN : self::FAILED);
        } finally {
            if ($isLocked) {
                // 外せないのは接続が切れたときで、ロックも残らない（RegisterEngineerLead と同じ）
                rescue(fn () => DB::scalar('select release_lock(?)', [RegisterEngineerLead::mutexName()], useReadPdo: false));
            }
        }
    }

    /**
     * ロックとトランザクションの中で呼ぶ
     */
    private function start(User $owner, SampleFiles $files): void
    {
        if ($this->mode->isActive()) {
            throw new DemoNotStartedException(self::RUNNING, isRunning: true);
        }
        if (($reason = self::blockedReason($owner)) !== null) {
            throw new DemoNotStartedException($reason);
        }

        $inserted = $this->sample->insert(now()->toImmutable(), $files);
        $counts = [];
        foreach (array_keys(DemoTables::counts($owner->id)) as $table) {
            $counts[$table] = $inserted[$table] ?? 0;
        }

        $run = new DemoRun;
        $run->forceFill([
            'id' => DemoRun::ONLY_ID, 'owner_user_id' => $owner->id, 'run_key' => (string) Str::uuid(), 'initial_counts' => $counts, 'started_at' => now(),
        ])->save();

        if (DemoTables::counts($owner->id, isLocked: true) !== $counts) {
            throw new DemoNotStartedException(self::INTERRUPTED);
        }

        // まだ確定していないので、始めたとは書かない。LOG_LEVEL を上げた環境でも残るよう warning にする。残せなければ始めない
        Log::warning('デモを始める', ['user_id' => $owner->id]);
    }

    /**
     * 始められない理由（始められるなら null）。何があるかを、種類の名前で出す
     */
    private static function blockedReason(User $owner): ?string
    {
        $found = array_map(DemoTables::label(...), array_keys(array_filter(DemoTables::counts($owner->id))));

        return $found === []
            ? null
            : 'デモを始められるのは、オーナー1人だけで、ほかに何も登録していないときだけです。本物のデータとサンプルのデータを、混ぜないためです。今あるもの: '.implode('、', $found).'。';
    }
}
