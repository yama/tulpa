<?php

namespace App\Actions;

use App\Enums\ContractPartyType;
use App\Exceptions\ChangedSinceOpenedException;
use App\Exceptions\ContractRuleViolationException;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\WorkRecordRevision;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 開始前の契約の登録内容を直す（ExecPlan 011 U6。project-contract-lifecycle.md「4.3」）。行は増やさず、その行の全項目
 * （案件・エンジニア・当事者の組み合わせ・開始日・終了日・条件）を書き換える
 *
 * - 直せるのは、操作を受け付けた時点の今日（日本時間の日付）が、開始日より前の日の契約だけ。今日は受け付けた時点
 *   （ロックを取る前）に1回だけ求め、ロックの中で読み直した契約の開始日と比べる（Contract::canBeCorrectedOn()）
 * - 直した値は登録と同じ規則で確かめる。終了日は開始日以降、条件の値は ContractRules::applyTerms()、直した先の組み合わせの
 *   ほかの契約と期間が重ならず、同じ暦月に掛からない（直す契約自身は比べる相手から除く）。開始日を今日より前の日へ直すことも
 *   できる（登録が過去の開始日を許すための帰結）
 * - ロックは、今のエンジニアと直した先のエンジニアの行を id の小さい順に取ってから契約を読み直す。読み直した契約のエンジニアが
 *   ロックしたエンジニアと違えば（別の修正が先に替えた）、何も変えずに拒否する（ContractRules::lockAndReload()。
 *   ExecPlan 011 の Decision Log）
 * - 稼働記録・その修正履歴・稼働報告のどれかが指す契約は直せない（ロックの中で確かめる）。ロックを待つ間に日付が変わり、開始日になって記録が付いた後に直すと、
 *   記録と修正履歴が直した先のエンジニアへ移り、前のエンジニアの氏名・修正理由などが見えてしまう（ExecPlan 015）。
 *   記録がすべて別の契約へ移っても、修正履歴と差戻しの報告は残るので、それぞれ確かめる（ExecPlan 017 U4）
 * - 直せる契約でも、画面を開いた時点の内容と、読み直した契約が違えば、上書きせずに断る（OpenedRow）
 * - 規則に反したら、何も変えずに ContractRuleViolationException を投げる。渡された $contract は古いことがあり、書き換えない。
 *   ロックと読み取りの約束は ContractRules
 */
final class CorrectContract
{
    /**
     * 開始日の当日か後の契約を直そうとしたときの文（修正の画面の理由にも出す）
     */
    public const STARTED = '登録内容を直せるのは、開始日より前の契約だけです。開始日からは、条件の変更か途中終了を使ってください。';

    /**
     * 稼働記録のある契約を直そうとしたときの文
     */
    public const HAS_WORK_RECORDS = 'この契約には稼働記録があるため、登録内容を直せません。条件の変更か途中終了を使ってください。';

    /**
     * 稼働記録は残っていないが、稼働記録の修正履歴（修正の前か後の契約）に出てくる契約を直そうとしたときの文
     */
    public const HAS_WORK_RECORD_REVISIONS = 'この契約には稼働記録の修正履歴があるため、登録内容を直せません。条件の変更か途中終了を使ってください。';

    /**
     * 稼働報告のある契約を直そうとしたときの文
     */
    public const HAS_WORK_REPORTS = 'この契約には稼働報告があるため、登録内容を直せません。条件の変更か途中終了を使ってください。';

    /**
     * @param  string  $openedKey  画面を開いた時点の OpenedRow::key()。送られなければ空文字
     * @return Contract 直した契約（渡されたのと同じ行を、読み直したもの）
     *
     * @throws ContractRuleViolationException 規則に反した
     * @throws ChangedSinceOpenedException 画面を開いた後に、契約の内容が変わっている
     */
    public function handle(
        Contract $contract,
        string $openedKey,
        Project $project,
        Engineer $engineer,
        ContractPartyType $partyType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        ContractTerms $terms,
    ): Contract {
        // 受け付けた時点の今日（4.3）。ロックを待つ間に日付が変わっても、この日で判定する
        $today = CarbonImmutable::today();

        $start = ContractRules::date($startDate);
        $end = ContractRules::date($endDate);
        ContractRules::assertPeriod($start, $end);
        $corrected = new Contract;
        ContractRules::applyTerms($corrected, $terms);

        return DB::transaction(function () use ($contract, $openedKey, $project, $engineer, $partyType, $start, $end, $corrected, $today): Contract {
            $current = ContractRules::lockAndReload($contract, $engineer->id);

            if (! $current->canBeCorrectedOn($today)) {
                throw new ContractRuleViolationException(self::STARTED);
            }

            if ($current->workRecords()->exists()) {
                throw new ContractRuleViolationException(self::HAS_WORK_RECORDS);
            }

            if (self::hasRevisions($current)) {
                throw new ContractRuleViolationException(self::HAS_WORK_RECORD_REVISIONS);
            }

            if ($current->workReports()->exists()) {
                throw new ContractRuleViolationException(self::HAS_WORK_REPORTS);
            }

            OpenedRow::assertUnchanged($current, $openedKey);
            ContractRules::assertNoConflict($project->id, $engineer->id, $partyType, $start, $end, $current->id);

            $current->project_id = $project->id;
            $current->engineer_id = $engineer->id;
            $current->contract_party_type = $partyType;
            $current->start_date = ContractRules::attribute($start);
            $current->end_date = ContractRules::attribute($end);
            $current->rate = $corrected->rate;
            $current->settlement_min = $corrected->settlement_min;
            $current->settlement_max = $corrected->settlement_max;
            $current->payment_terms_days = $corrected->payment_terms_days;
            $current->save();

            return $current;
        });
    }

    /**
     * 稼働記録の修正履歴が、修正の前か後の契約として、この契約を指しているか
     */
    private static function hasRevisions(Contract $contract): bool
    {
        return WorkRecordRevision::query()
            ->where(fn (Builder $either) => $either
                ->where('previous_contract_id', $contract->id)
                ->orWhere('new_contract_id', $contract->id))
            ->exists();
    }
}
