<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * 初回面談の候補日時と確定日時の入力（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。どちらも空にでき、確定日時は今より前でも後でもよい。
 * 欄そのものが無い送信では、空に戻さない
 */
final class SaveInterviewScheduleRequest extends EngineerLeadRecordRequest
{
    public const OPENED_KEY = 'opened_interview';

    protected const SCREEN = 'agent.engineers.leads.interview.edit';

    /** 候補日時の文字数の上限 */
    public const CANDIDATES_MAX = 500;

    /** 確定日時の欄の形（入力欄の type="datetime-local" が送る形） */
    public const FORMAT = 'Y-m-d\TH:i';

    private const FORMAT_MESSAGE = '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。';

    protected function prepareForValidation(): void
    {
        // 戻る先の画面を覚える（ReturnsToOwnScreen）。書き足すときも、親を先に呼ぶ
        parent::prepareForValidation();

        // ブラウザは改行を2文字で送る。画面で数えた文字数と上限がずれないようにそろえる（SkillSheetRequest と同じ）
        $candidates = $this->input('interview_candidates');
        if (is_string($candidates)) {
            $this->merge(['interview_candidates' => str_replace(["\r\n", "\r"], "\n", $candidates)]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'interview_candidates' => ['bail', 'present', 'nullable', 'string', 'max:'.self::CANDIDATES_MAX],
            'interview_scheduled_at' => ['bail', 'present', 'nullable', 'string', 'date_format:'.self::FORMAT, function (string $attribute, mixed $value, Closure $fail): void {
                // 1000年より前は、DB の日時の型が扱えない
                if ((int) $this->scheduledAt()?->year < 1000) {
                    $fail(self::FORMAT_MESSAGE);
                }
            }],
        ];
    }

    public function candidates(): ?string
    {
        $value = $this->input('interview_candidates');

        return is_string($value) ? $value : null;
    }

    public function scheduledAt(): ?CarbonImmutable
    {
        return $this->input('interview_scheduled_at') === null
            ? null
            : CarbonImmutable::createFromFormat('!'.self::FORMAT, $this->string('interview_scheduled_at')->toString())
                ?? throw new LogicException('確定日時の形を確かめる前に読んでいる');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'interview_candidates.present' => '面談の候補日時が送られませんでした。画面を開き直してください。',
            'interview_candidates.string' => '面談の候補日時は文字で入力してください。',
            'interview_scheduled_at.present' => self::FORMAT_MESSAGE,
            'interview_scheduled_at.string' => self::FORMAT_MESSAGE,
            'interview_scheduled_at.date_format' => self::FORMAT_MESSAGE,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['interview_candidates' => '面談の候補日時'];
    }
}
