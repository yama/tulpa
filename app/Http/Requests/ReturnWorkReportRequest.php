<?php

namespace App\Http\Requests;

use App\Actions\ReturnWorkReport;

/**
 * 稼働報告を差し戻す入力（ExecPlan 017 U1）。確かめるのはコメントの有無と長さだけ。報告の状態は操作（ReturnWorkReport）が確かめる
 */
final class ReturnWorkReportRequest extends ReviewWorkReportRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['comment' => ['bail', 'required', 'string', 'max:'.ClientRequest::TEXT_MAX]];
    }

    public function comment(): string
    {
        return $this->string('comment')->toString();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['comment.required' => ReturnWorkReport::COMMENT_REQUIRED];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['comment' => '差戻しのコメント'];
    }
}
