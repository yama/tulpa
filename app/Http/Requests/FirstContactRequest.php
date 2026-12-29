<?php

namespace App\Http\Requests;

use App\Actions\SaveFirstContact;
use App\Models\EngineerLead;
use App\View\OldInputScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 初回連絡を未実施に戻す入力と、記録・修正する入力（SaveFirstContactRequest）が共通で使う、見込みの取り出しと権限（ExecPlan 028 U3）
 */
class FirstContactRequest extends FormRequest
{
    /** 画面を開いた時点の記録（SaveFirstContact::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_contact';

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
     * 画面を開いた時点の記録。欄が無いか文字列でなければ空文字（今の記録と必ず違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * 画面が隠し欄に入れる、画面を開いた時点の記録。入力の誤りで開き直したときは、最初に開いた時点の値のまま送る
     * （今の値に替えると、間に入ったほかの人の記録に気づかずに上書きできてしまう）。先に OldInputScreen::keepOnlyFor() で、別の画面の入力を捨てておく
     */
    public static function openedKeyToSend(Request $request, EngineerLead $lead): string
    {
        $opened = $request->old(self::OPENED_KEY);

        return is_string($opened) ? $opened : SaveFirstContact::openedKey($lead);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [];
    }

    protected function failedValidation(Validator $validator): void
    {
        OldInputScreen::remember($this, $this->getRedirectUrl());

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route('agent.engineers.leads.first-contact.edit', $this->lead());
    }
}
