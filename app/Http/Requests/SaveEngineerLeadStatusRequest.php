<?php

namespace App\Http\Requests;

use App\Actions\SaveEngineerLeadStatus;
use App\Enums\EngineerLeadStatus;
use App\View\EngineerLeadDisplay;
use Illuminate\Validation\Rule;

/**
 * 見込みエンジニアの状態を変える入力（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。
 * 未判断も値を送る（SaveEngineerLeadStatus::UNDECIDED）。空や欄の無い送信で、未判断に戻さない
 */
final class SaveEngineerLeadStatusRequest extends EngineerLeadRecordRequest
{
    public const OPENED_KEY = 'opened_status';

    protected const SCREEN = 'agent.engineers.leads.state.edit';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [EngineerLeadDisplay::STATE_FIELD => ['bail', 'required', 'string', Rule::in(array_keys(EngineerLeadDisplay::stateOptions()))]];
    }

    /**
     * 変えた後の状態（null は未判断）
     */
    public function status(): ?EngineerLeadStatus
    {
        $key = $this->string(EngineerLeadDisplay::STATE_FIELD)->toString();

        return $key === SaveEngineerLeadStatus::UNDECIDED ? null : EngineerLeadStatus::from($key);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_fill_keys(array_map(fn (string $rule): string => EngineerLeadDisplay::STATE_FIELD.".{$rule}", ['required', 'string', 'in']), '状態は、選択肢から選んでください。');
    }
}
