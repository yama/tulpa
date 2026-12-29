<?php

namespace App\Http\Requests;

use App\Models\EngineerLead;
use App\Models\User;
use App\View\OldInputScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * 見込みエンジニアの担当者を決める入力（ExecPlan 028 U3。access-control-and-roles.md「6.10」）。担当者にできるのは、エージェントとオーナー。
 * 空は、担当者を外す（欄そのものが無い送信では外さない）。
 * 今の担当者は、ロールが変わっていても、そのまま保存できる
 */
final class AssignEngineerLeadRequest extends FormRequest
{
    private const MESSAGE = '担当者は、エージェントかオーナーから選んでください。';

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
        return ['assigned_agent_id' => ['bail', 'present', 'nullable', 'integer', Rule::exists(User::class, 'id')->where(fn (Builder $query) => $query
            ->whereIn('role', EngineerLead::assignableRoles())
            ->orWhere('id', $this->lead()->assigned_agent_id))]];
    }

    public function assignedAgentId(): ?int
    {
        return $this->input('assigned_agent_id') === null ? null : $this->integer('assigned_agent_id');
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_fill_keys(['assigned_agent_id.present', 'assigned_agent_id.integer', 'assigned_agent_id.exists'], self::MESSAGE);
    }

    protected function failedValidation(Validator $validator): void
    {
        OldInputScreen::remember($this, $this->getRedirectUrl());

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route('agent.engineers.leads.show', $this->lead());
    }
}
