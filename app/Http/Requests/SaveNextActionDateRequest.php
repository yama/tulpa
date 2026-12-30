<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * 次のアクション期日の入力（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。空にでき、過ぎた日でもよい。欄そのものが無い送信では、空に戻さない。
 * 正式登録済みの人に入れられないことは、操作（SaveNextActionDate）が確かめる
 */
final class SaveNextActionDateRequest extends EngineerLeadRecordRequest
{
    public const OPENED_KEY = 'opened_next_action';

    protected const SCREEN = 'agent.engineers.leads.next-action.edit';

    /** 期日の欄の形（入力欄の type="date" が送る形） */
    private const FORMAT = 'Y-m-d';

    private const FORMAT_MESSAGE = '次のアクション期日は日付（例: 2027-04-01）で入力してください。';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['next_action_on' => ['bail', 'present', 'nullable', 'string', 'date_format:'.self::FORMAT, function (string $attribute, mixed $value, Closure $fail): void {
            // 1000年より前は、DB の日付の型が扱えない
            if ((int) $this->nextActionDate()?->year < 1000) {
                $fail(self::FORMAT_MESSAGE);
            }
        }]];
    }

    public function nextActionDate(): ?CarbonImmutable
    {
        return $this->input('next_action_on') === null
            ? null
            : CarbonImmutable::createFromFormat('!'.self::FORMAT, $this->string('next_action_on')->toString())
                ?? throw new LogicException('期日の形を確かめる前に読んでいる');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_fill_keys(['next_action_on.present', 'next_action_on.string', 'next_action_on.date_format'], self::FORMAT_MESSAGE);
    }
}
