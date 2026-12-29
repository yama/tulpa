<?php

namespace App\Http\Requests;

use App\Actions\CorrectWorkRecord;
use App\Actions\WorkRecordValues;
use App\View\ReturnsToOwnScreen;

/**
 * 記録済みの日付・契約・作業開始・作業終了を直す入力（ExecPlan 015 U3。work-record-and-report-design.md「3.6」「4」）。
 *
 * - 確かめるのは、欄があることと形・長さだけ。稼働記録の規則は操作（CorrectWorkRecord）が確かめ、その例外の文を出す
 * - 契約が有るかはここで確かめない（WorkRecordRequest と同じ）
 */
final class CorrectWorkRecordRequest extends OwnWorkRecordRequest
{
    use ReturnsToOwnScreen;

    /** 画面を開いた時点の記録（CorrectWorkRecord::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_values';

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            ...WorkRecordRequest::segmentRules(),
            'reason' => ['bail', 'required', 'string', 'max:'.ClientRequest::TEXT_MAX],
        ];
    }

    /**
     * 画面を開いた時点の記録。欄が無いか文字列でなければ空文字（今の記録と必ず違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    public function newValues(): WorkRecordValues
    {
        return new WorkRecordValues(
            $this->integer('contract_id'),
            ContractRequest::dateOf($this, 'work_date'),
            WorkRecordRequest::timeOf($this, 'start_time'),
            WorkRecordRequest::timeOf($this, 'end_time'),
        );
    }

    public function reason(): string
    {
        return $this->string('reason')->toString();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...WorkRecordRequest::segmentMessages(), 'reason.required' => CorrectWorkRecord::REASON_REQUIRED];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [...WorkRecordRequest::segmentAttributes(), 'reason' => '修正理由'];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('engineer.work-records.edit', $this->workRecord());
    }
}
