<?php

namespace App\Actions;

use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Engineer;
use App\Models\WorkRecord;
use App\Models\WorkRecordRevision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 記録済みの日付・契約・作業開始・作業終了を、理由を付けて直し、修正履歴を1件残す（ExecPlan 015 U3。
 * work-record-and-report-design.md「3.6」「4」、contract-work-record-design.md「3」、open-questions.md「2.1」）。
 *
 * 同じトランザクションの中で、今の値を読む → 履歴を保存する → 記録を更新する、の順に行う。履歴の修正前の値は、ロックの中で読んだ値。
 * 修正者は、記録の持ち主のエンジニア本人（直せるのは本人だけ。WorkRecordPolicy）
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 本人の、エンジニアが当事者の組み合わせの契約の区間でない（WorkRecordRules::NOT_OWN）
 * 2. 今の契約と月の稼働報告が提出済みか確認済み（WorkRecordRules::assertMonthNotFixed）
 * 3. 作業終了が無い（先に CloseWorkRecord で閉じる）
 * 4. 画面を開いた時点の記録（openedKey()）と違う。別の画面の修正を、気づかずに上書きしない。値が元へ戻る修正や、別の記録の画面の値も見分ける
 * 5. 理由が空か空白だけ
 * 6. 何も変えていない
 * 7. 作業終了が作業開始より前か、今より後（WorkRecordRules::assertFinishedSegment）
 * 8. 日付か契約を変えるときだけ、変えた後の契約が 1 と同じ意味で本人のものでないか、変えた後の日付がその期間の外か、
 *    変えた後の契約と月の稼働報告が提出済みか確認済み。
 *    時刻だけなら契約の期間を見ない（途中終了などで期間外になった記録も直せる）
 * 9. 直した後の区間が、直した後の契約と日のほかの区間と時間が重なる（WorkRecordRules::assertNoOverlap）
 *
 * ロックと時刻の扱いは WorkRecordRules
 */
final class CorrectWorkRecord
{
    /**
     * 作業終了の無い区間のときの文
     */
    public const NOT_ENDED = '作業終了の無い区間は直せません。先に作業終了を入れてください。';

    /**
     * 画面を開いた後に、記録が直されていたときの文（2回押しの2つ目もこの文になる。1つ目は記録済み）
     */
    public const STALE = 'この稼働記録は、画面を開いた後に直されています。今の値と修正履歴を確かめて、必要ならもう一度直してください。';

    /**
     * 理由が空か空白だけのときの文
     */
    public const REASON_REQUIRED = '修正理由を入力してください。';

    /**
     * 何も変えていないときの文
     */
    public const UNCHANGED = '契約・日付・作業開始・作業終了のどれも変わっていません。直すところを変えてから送ってください。';

    /**
     * @param  WorkRecord  $record  直す区間（読み直すので、渡された値は古くてもよい）
     * @param  string  $openedKey  画面を開いた時点の値（openedKey()）
     * @param  WorkRecordValues  $new  直した後の値（契約が本人のものかは、ここで確かめる）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     * @return WorkRecord 直した区間
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(Engineer $engineer, WorkRecord $record, string $openedKey, WorkRecordValues $new, string $reason, CarbonImmutable $now): WorkRecord
    {
        return DB::transaction(function () use ($engineer, $record, $openedKey, $new, $reason, $now): WorkRecord {
            $current = WorkRecordRules::lockAndLoadOwnRecord($engineer, $record->id);
            WorkRecordRules::assertMonthNotFixed($current->contract_id, $current->work_date);

            if ($current->isInProgress()) {
                throw new WorkRecordRuleViolationException(self::NOT_ENDED);
            }

            $previous = WorkRecordValues::of($current);
            $reason = Str::trim($reason);

            if ($openedKey !== self::openedKey($current)) {
                throw new WorkRecordRuleViolationException(self::STALE);
            }

            if ($reason === '') {
                throw new WorkRecordRuleViolationException(self::REASON_REQUIRED);
            }

            if ($new->key() === $previous->key()) {
                throw new WorkRecordRuleViolationException(self::UNCHANGED);
            }

            WorkRecordRules::assertFinishedSegment($new->workDate, $new->startTime, $new->endTime, $now);
            $newContractId = self::newContractId($engineer, $current, $previous, $new);
            WorkRecordRules::assertNoOverlap($newContractId, $new->workDate, $new->startTime, $new->endTime, $now, $current->id);

            $revision = new WorkRecordRevision;
            $revision->work_record_id = $current->id;
            $revision->changed_by_user_id = $engineer->user_id;
            $revision->previous_contract_id = $current->contract_id;
            $revision->previous_work_date = ContractRules::attribute($previous->workDate);
            $revision->previous_start_time = $previous->startTime;
            $revision->previous_end_time = $previous->endTime;
            $revision->new_contract_id = $newContractId;
            $revision->new_work_date = ContractRules::attribute($new->workDate);
            $revision->new_start_time = $new->startTime;
            $revision->new_end_time = $new->endTime;
            $revision->reason = $reason;
            $revision->save();

            $current->contract_id = $newContractId;
            $current->work_date = ContractRules::attribute($new->workDate);
            $current->start_time = $new->startTime;
            $current->end_time = $new->endTime;
            $current->save();

            return $current;
        });
    }

    /**
     * 画面を開いた時点の記録を表す文字列。記録の id・最後の修正履歴の id・今の値をつなぐ（作業終了のある区間だけに使う）。
     * 値だけだと、直した後に元の値へ戻ったことと、値の同じ別の記録を見分けられない
     */
    public static function openedKey(WorkRecord $record): string
    {
        $latest = $record->revisions()->orderByDesc('id')->first(['id']);

        return implode(' ', [$record->id, $latest === null ? 0 : $latest->id, WorkRecordValues::of($record)->key()]);
    }

    /**
     * 直した後の契約の id。日付か契約を変えるときだけ、その契約を読んで、本人のものか・変えた後の日付が期間の中か・その月が固まっていないかを確かめる
     *
     * @return int<0, max>
     */
    private static function newContractId(Engineer $engineer, WorkRecord $current, WorkRecordValues $previous, WorkRecordValues $new): int
    {
        if ($new->contractId === $previous->contractId && $new->workDate->equalTo($previous->workDate)) {
            return $current->contract_id;
        }

        $contract = WorkRecordRules::loadOwnContract($engineer, $new->contractId);

        if (! $contract->coversDay($new->workDate)) {
            throw new WorkRecordRuleViolationException(AddWorkRecord::OUT_OF_PERIOD);
        }

        WorkRecordRules::assertMonthNotFixed($contract->id, $new->workDate, '直した後の契約');

        return $contract->id;
    }
}
