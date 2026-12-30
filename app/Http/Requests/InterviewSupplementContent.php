<?php

namespace App\Http\Requests;

/**
 * 面談の補足の本文の入力。ログインした本人（WriteInterviewSupplementRequest）と、リンクを受け取った人（SendInterviewSupplementRequest）で同じにする。
 * 受け取るのは本文だけ
 */
trait InterviewSupplementContent
{
    protected function prepareForValidation(): void
    {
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
        return ['content' => ['bail', 'required', 'string', 'max:'.WriteInterviewSupplementRequest::CONTENT_MAX]];
    }

    public function supplementContent(): string
    {
        return $this->string('content')->toString();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['content.string' => '面談の補足は文字で入力してください。'];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['content' => '面談の補足'];
    }
}
