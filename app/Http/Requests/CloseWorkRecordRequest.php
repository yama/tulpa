<?php

namespace App\Http\Requests;

/**
 * 作業終了の無い区間を閉じる入力（ExecPlan 015 U2。work-record-and-report-design.md「3.6」）。受け取るのは作業終了だけ。
 * 確かめるのは、欄があることと形だけ。稼働記録の規則は操作（CloseWorkRecord）が確かめる
 */
final class CloseWorkRecordRequest extends OwnWorkRecordRequest
{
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
