<?php

namespace App\Http\Requests;

use App\Actions\WorkReportRules;
use App\Models\User;
use App\Models\WorkReport;
use App\View\ReturnsToOwnScreen;
use App\View\WorkRecordDisplay;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * 稼働報告1件を確認する入力と、差し戻す入力（ReturnWorkReportRequest）が共通で使う、報告の取り出しと権限（ExecPlan 017 U1）。
 * クライアント担当者の画面と、エージェント用の画面（同 U3）の両方が使う。
 * 確認・差戻しをしてよい人か（WorkReportPolicy::review）は、欄の検査より先に見る。範囲外の報告と無い報告は、送った値にかかわらず 404
 */
class ReviewWorkReportRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 画面を開いた時点の報告（WorkReportRules::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_report';

    private ?WorkReport $report = null;

    public function authorize(): Response
    {
        return Gate::inspect('review', $this->workReport());
    }

    /**
     * ルートの報告（無ければ 404）
     */
    public function workReport(): WorkReport
    {
        return $this->report ??= WorkReport::query()->withClientNames()->whereKey($this->route('workReport'))->firstOrFail();
    }

    /**
     * 確認か差戻しをする人
     */
    public function actor(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }

    /**
     * 画面を開いた時点の報告。欄が無いか文字列でなければ空文字（今の報告と必ず違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * 画面が隠し欄に入れる、画面を開いた時点の報告。コメントの誤りで開き直したときは、最初に開いた時点の値のまま送る
     * （今の値に替えると、間に入った変更に気づかずに操作できてしまう）
     *
     * @param  WorkReport  $report  WorkReport::withLatestEventId で読んだもの
     */
    public static function openedKeyToSend(Request $request, WorkReport $report): string
    {
        $opened = $request->old(self::OPENED_KEY);

        return is_string($opened) ? $opened : WorkReportRules::openedKey($report);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        $report = $this->workReport();

        return $this->routeIs('client.*')
            ? route('client.work-reports.show', $report)
            : route('agent.clients.contracts.work-reports.show', [$report->contract_id, WorkRecordDisplay::monthValue($report->target_month)]);
    }
}
