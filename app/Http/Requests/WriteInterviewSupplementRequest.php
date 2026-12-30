<?php

namespace App\Http\Requests;

use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\Services\OwnEngineerLead;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 本人が面談の補足を書く入力（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。受け取るのは本文だけで、どの見込みへの補足かはログインしている
 * 人（OwnEngineerLead）、日時は操作（WriteInterviewSupplement）が決める
 */
final class WriteInterviewSupplementRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 本文の文字数の上限（面談メモと揃える） */
    public const CONTENT_MAX = WriteInterviewNoteRequest::CONTENT_MAX;

    private ?EngineerLead $ownLead = null;

    public function authorize(#[CurrentUser] User $user): Response
    {
        $this->ownLead = OwnEngineerLead::find($user);

        return $this->ownLead === null ? Response::denyAsNotFound() : Gate::inspect('create', [InterviewSupplement::class, $this->ownLead]);
    }

    /**
     * 補足を書く見込み（権限を確かめた後に呼ぶ）
     */
    public function ownLead(): EngineerLead
    {
        return $this->ownLead ?? throw new LogicException('権限を確かめる前に、自分の登録を読んでいる');
    }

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
        return ['content' => ['bail', 'required', 'string', 'max:'.self::CONTENT_MAX]];
    }

    public function supplementContent(): string
    {
        return $this->string('content')->toString();
    }

    protected function getRedirectUrl(): string
    {
        return route('engineer.profile.interview-supplements.create');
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
