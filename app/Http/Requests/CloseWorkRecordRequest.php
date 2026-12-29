<?php

namespace App\Http\Requests;

use App\View\ReturnsToOwnScreen;

/**
 * 作業終了の無い区間を閉じる入力（ExecPlan 015 U2。work-record-and-report-design.md「3.6」）。受け取るのは作業終了だけ。
 * 確かめるのは、欄があることと形だけ。稼働記録の規則は操作（CloseWorkRecord）が確かめる
 */
final class CloseWorkRecordRequest extends OwnWorkRecordRequest
{
    use ReturnsToOwnScreen;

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

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('engineer.work-records.close.edit', $this->workRecord());
    }
}
