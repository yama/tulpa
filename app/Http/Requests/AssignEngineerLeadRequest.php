<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\EngineerLead;
use App\Models\User;
use App\View\ReturnsToOwnScreen;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 見込みエンジニアの担当者を決める入力（ExecPlan 028 U3。access-control-and-roles.md「6.10」）。担当者にできるのは、エージェントとオーナー。
 * 空は、担当者を外す（欄そのものが無い送信では外さない）。
 * 無効のエージェントは選べない（同「6.14」）。今の担当者は、ロールが変わっていても無効でも、そのまま保存できる
 */
final class AssignEngineerLeadRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    private const MESSAGE = '担当者は、エージェントかオーナーから選んでください。';

    public const DEACTIVATED = '選んだ人は無効になっているので、担当者にできません。ほかの人を選んでください。';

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
        return ['assigned_agent_id' => ['bail', 'present', 'nullable', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->lead()->assignableAgents()->whereKey($value)->doesntExist()) {
                $agent = User::query()->where('role', UserRole::Agent)->whereKey($value)->first(['role', 'is_active']);
                $fail($agent?->isDeactivated() === true ? self::DEACTIVATED : self::MESSAGE);
            }
        }]];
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
        return array_fill_keys(['assigned_agent_id.present', 'assigned_agent_id.integer'], self::MESSAGE);
    }

    protected function getRedirectUrl(): string
    {
        return route('agent.engineers.leads.show', $this->lead());
    }
}
