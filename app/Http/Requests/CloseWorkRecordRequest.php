<?php

namespace App\Http\Requests;

use App\Models\WorkRecord;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * 作業終了の無い区間を閉じる入力（ExecPlan 015 U2。work-record-and-report-design.md「3.6」）。受け取るのは作業終了だけ。
 *
 * - 確かめるのは、欄があることと形だけ。稼働記録の規則は操作（CloseWorkRecord）が確かめる
 * - 本人の記録か（WorkRecordPolicy::update）は、欄の検査より先に見る。他人の記録と無い記録は、送った値にかかわらず 404
 */
final class CloseWorkRecordRequest extends FormRequest
{
    private ?WorkRecord $record = null;

    public function authorize(): Response
    {
        return Gate::inspect('update', $this->workRecord());
    }

    /**
     * ルートの区間（無ければ 404）
     */
    public function workRecord(): WorkRecord
    {
        return $this->record ??= WorkRecord::query()->withContractNames()->whereKey($this->route('workRecord'))->firstOrFail();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['end_time' => WorkRecordRequest::TIME_RULES];
    }

    public function endTime(): string
    {
        return WorkRecordRequest::timeOf($this, 'end_time');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['end_time.date_format' => WorkRecordRequest::END_TIME_FORMAT_MESSAGE];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['end_time' => '作業終了'];
    }
}
