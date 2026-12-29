<?php

namespace App\Http\Requests;

use App\Actions\SaveEngineerLeadStatus;
use App\Enums\EngineerLeadStatus;
use App\Models\EngineerLead;
use App\View\EngineerLeadDisplay;
use App\View\OldInputScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * 見込みエンジニアの状態を変える入力（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。
 * 未判断も値を送る（SaveEngineerLeadStatus::UNDECIDED）。空や欄の無い送信で、未判断に戻さない
 */
final class SaveEngineerLeadStatusRequest extends FormRequest
{
    /** 画面を開いた時点の状態（SaveEngineerLeadStatus::key()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_status';

    public function authorize(): Response
    {
        return Gate::inspect('update', $this->lead());
    }

    private function lead(): EngineerLead
    {
        $lead = $this->route('engineerLead');

        return $lead instanceof EngineerLead ? $lead : throw new LogicException('見込みエンジニアを結び付けるルートの外で使っている');
    }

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
     * 画面を開いた時点の状態。欄が無いか文字列でなければ空文字（今の状態と必ず違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * 画面が隠し欄に入れる、画面を開いた時点の状態。入力の誤りで開き直したときは、最初に開いた時点の値のまま送る
     * （FirstContactRequest::openedKeyToSend() と同じ理由）。先に OldInputScreen::keepOnlyFor() で、別の見込みの入力を捨てておく
     */
    public static function openedKeyToSend(Request $request, EngineerLead $lead): string
    {
        $opened = $request->old(self::OPENED_KEY);

        return is_string($opened) ? $opened : SaveEngineerLeadStatus::key($lead->status);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_fill_keys(array_map(fn (string $rule): string => EngineerLeadDisplay::STATE_FIELD.".{$rule}", ['required', 'string', 'in']), '状態は、選択肢から選んでください。');
    }

    protected function failedValidation(Validator $validator): void
    {
        OldInputScreen::remember($this, $this->getRedirectUrl());

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route('agent.engineers.leads.state.edit', $this->lead());
    }
}
