<?php

namespace App\Http\Requests;

use App\View\ReturnsToOwnScreen;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 稼働記録の手動入力（ExecPlan 015 U1。work-record-and-report-design.md「3.6」）。
 *
 * - 確かめるのは、4つの欄があることと形だけ。稼働記録の規則は操作（AddWorkRecord）が確かめ、その例外の文を出す
 * - 契約が有るかはここで確かめない（exists を使わない）。無い契約と他人の契約を、操作が同じ文で拒否する
 *   （access-control-and-roles.md「6.4」。ロールの制限はルート）
 */
final class WorkRecordRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 時刻の欄の形（入力欄の type="time" が送る形） */
    private const TIME_FORMAT = 'H:i';

    /** 時刻の欄の規則（作業終了だけを入れる CloseWorkRecordRequest も使う） */
    public const TIME_RULES = ['bail', 'required', 'string', 'date_format:'.self::TIME_FORMAT];

    public const END_TIME_FORMAT_MESSAGE = '作業終了は時刻（例: 09:00）で入力してください。';

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return self::segmentRules();
    }

    /**
     * 区間の4つの欄の規則（手動入力と、記録済みの値を直す CorrectWorkRecordRequest で共通）
     *
     * @return array<string, list<string>>
     */
    public static function segmentRules(): array
    {
        return [
            'contract_id' => ['bail', 'required', 'integer'],
            'work_date' => ContractRequest::DATE_RULES,
            'start_time' => self::TIME_RULES,
            'end_time' => self::TIME_RULES,
        ];
    }

    public function contractId(): int
    {
        return $this->integer('contract_id');
    }

    public function workDate(): CarbonImmutable
    {
        return ContractRequest::dateOf($this, 'work_date');
    }

    public function startTime(): string
    {
        return self::timeOf($this, 'start_time');
    }

    public function endTime(): string
    {
        return self::timeOf($this, 'end_time');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::segmentMessages();
    }

    /**
     * 区間の4つの欄の誤りの文（segmentRules と同じく共通）
     *
     * @return array<string, string>
     */
    public static function segmentMessages(): array
    {
        return [
            'contract_id.required' => '契約を選んでください。',
            'contract_id.integer' => '契約は選択肢から選んでください。',
            'start_time.date_format' => '作業開始は時刻（例: 09:00）で入力してください。',
            'end_time.date_format' => self::END_TIME_FORMAT_MESSAGE,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return self::segmentAttributes();
    }

    /**
     * 区間の4つの欄の名前（segmentRules と同じく共通）
     *
     * @return array<string, string>
     */
    public static function segmentAttributes(): array
    {
        return [
            'contract_id' => '契約',
            'work_date' => '日付',
            'start_time' => '作業開始',
            'end_time' => '作業終了',
        ];
    }

    /**
     * 入力の時刻を、保存する形（'H:i:00'）にする（検査を通った後に呼ぶ）
     */
    public static function timeOf(FormRequest $request, string $key): string
    {
        return $request->string($key)->toString().':00';
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('engineer.work-records.create');
    }
}
