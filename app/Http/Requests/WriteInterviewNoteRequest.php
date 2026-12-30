<?php

namespace App\Http\Requests;

use App\Models\InterviewNote;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * 面談メモを書く入力（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。受け取るのは本文だけで、書いた人・日時・見せる相手・見込みは、
 * 操作（WriteInterviewNote）と URL が決める。足すだけなので、画面を開いた時点の記録は使わない
 */
final class WriteInterviewNoteRequest extends EngineerLeadRecordRequest
{
    protected const SCREEN = 'agent.engineers.leads.interview-notes.create';

    /** 本文の文字数の上限 */
    public const CONTENT_MAX = 5000;

    public function authorize(): Response
    {
        $lead = parent::authorize();

        return $lead->allowed() ? Gate::inspect('create', InterviewNote::class) : $lead;
    }

    protected function prepareForValidation(): void
    {
        // 戻る先の画面を覚える（ReturnsToOwnScreen）。書き足すときも、親を先に呼ぶ
        parent::prepareForValidation();

        // ブラウザは改行を2文字で送る。画面で数えた文字数と上限がずれないようにそろえる（SkillSheetRequest と同じ）
        $content = $this->input('content');
        if (is_string($content)) {
            $this->merge(['content' => str_replace(["\r\n", "\r"], "\n", $content)]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['content' => ['bail', 'required', 'string', 'max:'.self::CONTENT_MAX]];
    }

    public function noteContent(): string
    {
        return $this->string('content')->toString();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['content.string' => '面談メモは文字で入力してください。'];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['content' => '面談メモ'];
    }
}
