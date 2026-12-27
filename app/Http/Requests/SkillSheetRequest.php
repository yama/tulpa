<?php

namespace App\Http\Requests;

use App\Actions\SaveSkillSheet;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * スキルシートの登録と編集の入力（ExecPlan 018 U1・U2。ui-and-screen-design.md「3.1」）。
 *
 * - 権限は入力の検査の前に Policy で判定する。登録済みなら編集、まだ無ければ登録の許可を見る。持ち主は入力に無い（ログインしているエンジニア）
 * - 確かめるのは型と列の上限だけ。任意の欄も present でキーを求める（ClientRequest と揃える）
 */
final class SkillSheetRequest extends FormRequest
{
    /** 画面に見せた時点の内容（SaveSkillSheet::openedKey()）を送る隠し欄の名前 */
    public const OPENED_KEY = 'opened_content';

    public function authorize(#[CurrentUser] User $user): Response
    {
        $skillSheet = $user->engineer === null ? null : SaveSkillSheet::current($user->engineer);

        return $skillSheet === null
            ? Gate::inspect('create', SkillSheet::class)
            : Gate::inspect('update', $skillSheet);
    }

    /**
     * 改行を LF に揃える。ブラウザは CRLF で送るので、そのままでは改行の分だけ上限に早く達し、保存済みの LF の文とも違う内容になる
     */
    protected function prepareForValidation(): void
    {
        foreach (array_keys($this->rules()) as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => str_replace(["\r\n", "\r"], "\n", $value)]);
            }
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'skills' => ['required', 'string', 'max:'.ClientRequest::TEXT_MAX],
            'ai_skills' => ['present', 'nullable', 'string', 'max:'.ClientRequest::TEXT_MAX],
            'experience' => ['present', 'nullable', 'string', 'max:'.ClientRequest::TEXT_MAX],
        ];
    }

    /**
     * 画面に見せた時点の内容。欄が無いか文字列でなければ空文字（どの内容とも違うので、操作が拒否する）
     */
    public function openedKey(): string
    {
        $value = $this->input(self::OPENED_KEY);

        return is_string($value) ? $value : '';
    }

    /**
     * 保存する内容（検査を通った後に呼ぶ）。空の任意の欄は null
     *
     * @return array{skills: string, ai_skills: ?string, experience: ?string}
     */
    public function content(): array
    {
        return [
            'skills' => $this->string('skills')->toString(),
            'ai_skills' => $this->filled('ai_skills') ? $this->string('ai_skills')->toString() : null,
            'experience' => $this->filled('experience') ? $this->string('experience')->toString() : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'skills' => 'スキル',
            'ai_skills' => 'AIスキル',
            'experience' => '経験',
        ];
    }
}
