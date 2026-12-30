<?php

namespace App\Http\Requests;

use App\Actions\ContractTerms;
use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\View\ReturnsToOwnScreen;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use LogicException;

/**
 * 契約の開始前の修正（登録内容の修正）の入力（ExecPlan 011 U6。project-contract-lifecycle.md「4.3」）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートに契約だけがあれば update、ほかは例外）
 * - 直す契約はルートから取り、本文の id は使わない。開始前の修正は案件も直せる（4.3 の全項目）ので、直した先の案件
 *   （project_id）とエンジニア（engineer_id）は本文から取り、存在だけを確かめる
 * - 確かめるのは型と列の上限だけ（ExecPlan 011 の Decision Log）。開始日より前か、登録と同じ規則（終了日は開始日以降、
 *   条件の値、重なりと暦月）は、操作（CorrectContract・ContractRules）が確かめ、その例外の文を出す
 */
final class ContractCorrectionRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    public function authorize(): Response
    {
        $contract = $this->route('contract');

        return match (true) {
            $contract instanceof Contract && $this->route('project') === null => Gate::inspect('update', $contract),
            default => throw new LogicException('ContractCorrectionRequest を、契約だけを結び付けるルートの外で使っている'),
        };
    }

    /**
     * @return array<string, list<string|Enum|Exists>>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['bail', 'required', 'integer', Rule::exists(Project::class, 'id')],
            ...ContractRequest::contractRules(),
        ];
    }

    /**
     * 選んだ案件（検査を通った後に呼ぶ。操作が使うのは id だけ）
     */
    public function project(): Project
    {
        return Project::query()->findOrFail($this->integer('project_id'), ['id']);
    }

    public function engineer(): Engineer
    {
        return ContractRequest::engineerOf($this);
    }

    public function partyType(): ContractPartyType
    {
        return ContractRequest::partyTypeOf($this);
    }

    public function startDate(): CarbonImmutable
    {
        return ContractRequest::dateOf($this, 'start_date');
    }

    public function endDate(): CarbonImmutable
    {
        return ContractRequest::dateOf($this, 'end_date');
    }

    public function terms(): ContractTerms
    {
        return ContractRequest::termsOf($this);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'project_id.required' => '案件を選んでください。',
            ...ContractRequest::contractMessages(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'project_id' => '案件',
            ...ContractRequest::contractAttributes(),
        ];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('agent.clients.contracts.edit', $this->route('contract'));
    }
}
