<?php

namespace App\Http\Requests;

use App\Enums\FirstContactMethod;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * 初回連絡を記録する・直す入力（ExecPlan 028 U3。open-questions.md「2.14」）。日時は今と同じ分まで
 */
final class SaveFirstContactRequest extends FirstContactRequest
{
    /** 日時の欄の形（入力欄の type="datetime-local" が送る形） */
    public const FORMAT = 'Y-m-d\TH:i';

    private const FORMAT_MESSAGE = '連絡した日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'contacted_at' => ['bail', 'required', 'string', 'date_format:'.self::FORMAT, function (string $attribute, mixed $value, Closure $fail): void {
                $contactedAt = $this->contactedAt();
                // 1000年より前は、DB の日時の型が扱えない
                if ($contactedAt->year < 1000) {
                    $fail(self::FORMAT_MESSAGE);
                } elseif ($contactedAt->isFuture()) {
                    $fail('連絡した日時は、今より後にできません。');
                }
            }],
            'method' => ['bail', 'required', 'string', Rule::enum(FirstContactMethod::class)],
        ];
    }

    public function contactedAt(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!'.self::FORMAT, $this->string('contacted_at')->toString())
            ?? throw new LogicException('連絡した日時の形を確かめる前に読んでいる');
    }

    public function contactMethod(): FirstContactMethod
    {
        return FirstContactMethod::from($this->string('method')->toString());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'contacted_at.date_format' => self::FORMAT_MESSAGE,
            'method.required' => '連絡の手段を選んでください。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['contacted_at' => '連絡した日時', 'method' => '連絡の手段'];
    }
}
