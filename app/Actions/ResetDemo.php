<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Exceptions\DemoNotResetException;
use App\Models\DemoRun;
use App\Models\EngineerLeadFile;
use App\Models\User;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use App\Services\DemoTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * デモをリセットする（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。業務の表の全部の行と、オーナーのほかの人と、行が指すファイルを消し、始める前に戻す。
 * 行ってよい人かは、呼ぶ側が先に確かめる（DemoRunPolicy::deleteAny）
 *
 * 本物のデータを消さないための守り（どれか1つでも外れたら、DB もファイルも変えない）:
 *
 * - 印の行がある。ロックしてから読むので、2人が同時に押しても、消すのは1回だけ
 * - 押した人が、印に書いたオーナーで、今もオーナー
 * - @demo.example.com のエージェント・エンジニア・クライアント担当者が、1人ずつは居る。印だけが残った DB（古いバックアップを戻したなど）では、居ない
 * - 画面に出した件数と始めた回（$seen）が、今と同じ。全部の表を、ほかの接続が行を足せないようにロックして数える
 * - 消した行の数が、数えた数と同じ。ロックが効かない分離レベルの DB でも、見せていない行を消さないため
 *
 * 行は、外部キーの順に DELETE で消す。TRUNCATE は途中で確定してしまうので使わず、外部キーの検査も止めない。
 * ファイルは、行を消してから、確定する前に消す（DeleteEngineerLead と同じ）。消せなければ DB を元に戻す。先に消えたファイルがあっても、もう一度リセットできる
 */
final class ResetDemo
{
    public const OVER = 'デモ中ではありません。リセットは既に済んだか、デモを始めていません。今の操作では、何も消していません。';

    public const OWNER_MISSING = 'デモを始めたオーナーと違うので、リセットできません。何も消していません。';

    public const PEOPLE_MISSING = 'デモの人（エージェント・エンジニア・クライアント担当者）が見つからないので、リセットできません。本物のデータかもしれないので、何も消していません。Tulpa を設置した人に確かめてもらってください。';

    public const CHANGED = '画面を開いた後に、件数が変わったか、デモが始め直されています。何も消していません。今の件数を確かめて、もう一度リセットしてください。';

    /** ファイルを消し始めた後に失敗した。DB は戻るが、先に消えたファイルは戻らない */
    private const FILES_MAY_BE_LOST = '登録した内容は元に戻しましたが、添付のファイルは、一部が消えていることがあります。もう一度リセットできます。';

    public const FILE_NOT_DELETED = 'ファイルを消せなかったので、リセットをやめました。'.self::FILES_MAY_BE_LOST.'もう一度押しても同じときは、Tulpa を設置した人に、ファイルの置き場所の権限を確かめてもらってください。';

    /** 確定（COMMIT）の所で失敗した。DB の側では確定していることがある */
    public const UNCERTAIN = 'リセットできたかを確かめられませんでした。画面を開き直して確かめてください。上に「デモ中」と出ていなければ、リセットは済んでいます。まだ出ていれば、もう一度リセットしてください。';

    public const FAILED = 'リセットできませんでした。データは元のままです。もう一度押しても同じときは、Tulpa を設置した人に、ログを確かめてもらってください。';

    /** ファイルを消し始めた後の、思わぬ失敗 */
    public const FAILED_AFTER_FILES = 'リセットできませんでした。'.self::FILES_MAY_BE_LOST.'もう一度押しても同じときは、Tulpa を設置した人に、ログを確かめてもらってください。';

    /** デモの人が居ると言うために、1人ずつは要るロール */
    private const DEMO_ROLES = [UserRole::Agent, UserRole::Engineer, UserRole::ClientContact];

    /**
     * トランザクションの外から呼ぶ
     *
     * @param  string  $seen  画面に出した件数の目印（DemoRun::seenKey()）
     *
     * @throws DemoNotResetException
     */
    public function handle(User $owner, string $seen): void
    {
        $isWritten = $isDeletingFiles = false;
        try {
            DB::transaction(function () use ($owner, $seen, &$isWritten, &$isDeletingFiles): void {
                self::reset($owner, $seen, $isDeletingFiles);
                $isWritten = true;
            });
        } catch (DemoNotResetException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            DemoFailure::log($isWritten ? 'デモのリセットの確定に失敗した。確定しているかは、画面を開いて確かめる' : 'デモをリセットできなかった', $exception);

            throw $isWritten ? new DemoNotResetException(self::UNCERTAIN, isUncertain: true) : new DemoNotResetException($isDeletingFiles ? self::FAILED_AFTER_FILES : self::FAILED);
        }
    }

    /**
     * @param  bool  $isDeletingFiles  戻す値。ファイルを1つでも消し始めたか。true の後の失敗では、DB を戻しても、全部が元のままとは言えない
     */
    private static function reset(User $owner, string $seen, bool &$isDeletingFiles): void
    {
        $run = DemoRun::query()->lockForUpdate()->first() ?? throw new DemoNotResetException(self::OVER, isOver: true);
        self::assertDemo($run, $owner);

        $counts = DemoTables::counts($owner->id, isLocked: true);
        if (! hash_equals($run->seenKey($counts), $seen)) {
            throw new DemoNotResetException(self::CHANGED);
        }

        $files = self::files();
        foreach ([...array_keys(DemoTables::EMPTIED), ...DemoTables::SELECTED] as $table) {
            $deleted = DemoTables::rows($table, $owner->id)->delete();
            if (isset($counts[$table]) && $deleted !== $counts[$table]) {
                throw new DemoNotResetException(self::CHANGED);
            }
        }
        $run->delete();

        // ファイルは戻せないので、消す前に残す（残せなければ、DB も戻る）。まだ確定していないので、済んだとは書かない。LOG_LEVEL を上げた環境でも残るよう warning にする
        Log::warning('デモのリセットで、DB の行を消した。続けてファイルを消し、確定する', ['user_id' => $owner->id, 'counts' => array_filter($counts), 'files' => count($files)]);

        foreach ($files as [$disk, $path]) {
            $isDeletingFiles = true;
            if (! StoredFile::delete($disk, $path)) {
                Log::error('リセットで、ファイルを消せなかった', ['path' => $path]);

                throw new DemoNotResetException(self::FILE_NOT_DELETED);
            }
        }
    }

    /**
     * この DB が、このオーナーの始めたデモのままか
     */
    private static function assertDemo(DemoRun $run, User $owner): void
    {
        if ($run->owner_user_id !== $owner->id || ! User::query()->whereKey($owner->id)->where('role', UserRole::Owner)->exists()) {
            throw new DemoNotResetException(self::OWNER_MISSING);
        }

        foreach (self::DEMO_ROLES as $role) {
            if (! User::query()->where('role', $role)->where('email', 'like', '%@'.DemoSample::MAIL_DOMAIN)->exists()) {
                throw new DemoNotResetException(self::PEOPLE_MISSING);
            }
        }
    }

    /**
     * 消える行が指すファイル（ディスクと場所）。数えた後の、最新の行を読む
     *
     * @return list<array{string, string}>
     */
    private static function files(): array
    {
        $files = [];
        foreach (WorkReportFile::query()->lockForUpdate()->get(['id', 'path']) as $file) {
            $files[] = [WorkReportFile::DISK, $file->path];
        }
        foreach (EngineerLeadFile::query()->lockForUpdate()->get(['id', 'path']) as $file) {
            $files[] = [EngineerLeadFile::DISK, $file->path];
        }

        return $files;
    }
}
