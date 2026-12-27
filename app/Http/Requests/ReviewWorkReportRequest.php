<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\WorkReport;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 稼働報告1件を確認する入力と、差し戻す入力（ReturnWorkReportRequest）が共通で使う、報告の取り出しと権限（ExecPlan 017 U1）。
 * 確認・差戻しをしてよい人か（WorkReportPolicy::review）は、欄の検査より先に見る。範囲外の報告と無い報告は、送った値にかかわらず 404
 */
class ReviewWorkReportRequest extends FormRequest
{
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
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
