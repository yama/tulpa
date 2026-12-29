<?php

namespace App\Http\Requests;

use App\Models\EngineerLead;
use App\View\OldInputScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 見込みエンジニアの記録（状態・面談・次のアクション期日）を直す入力の共通の部分（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 権限と、画面を開いた時点の記録の受け渡しと、入力の誤りで戻る画面を持つ
 */
abstract class EngineerLeadRecordRequest extends FormRequest
{
    /** @var string 画面を開いた時点の記録を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_record';

    /** @var string 入力する画面のルートの名前 */
    protected const SCREEN = '';

    /**
     * @return array<string, list<mixed>>
     */
    abstract public function rules(): array;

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
        $value = $this->input(static::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * 画面が隠し欄に入れる、画面を開いた時点の記録。入力の誤りで開き直したときは、最初に開いた時点の値のまま送る
     * （FirstContactRequest::openedKeyToSend() と同じ理由）。先に OldInputScreen::keepOnlyFor() で、別の見込みの入力を捨てておく
     */
    public static function openedKeyToSend(Request $request, string $currentKey): string
    {
        $opened = $request->old(static::OPENED_KEY);

        return is_string($opened) ? $opened : $currentKey;
    }

    protected function failedValidation(Validator $validator): void
    {
        OldInputScreen::remember($this, $this->getRedirectUrl());

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route(static::SCREEN, $this->lead());
    }
}
