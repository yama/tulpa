<?php

namespace App\Http\Requests;

use App\Actions\ContractTerms;
use App\Models\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 契約の条件の変更の入力（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートに契約だけがあれば update、ほかは例外）
 * - 案件・エンジニア・当事者の組み合わせは本文から取らない。新しい条件の契約は、今の契約と同じ組み合わせ（ChangeContractTerms）
 * - 確かめるのは型と列の上限だけ（ExecPlan 011 の Decision Log）。新しい条件の開始日は毎月1日で今の契約の期間の中、
 *   終了日は開始日以降、条件の値、重なりと暦月は、操作（ChangeContractTerms・ContractRules）が確かめ、その例外の文を出す
 */
final class ContractTermsRequest extends FormRequest
{
    public function authorize(): Response
    {
        $contract = $this->route('contract');

        return match (true) {
            $contract instanceof Contract && $this->route('project') === null => Gate::inspect('update', $contract),
            default => throw new LogicException('ContractTermsRequest を、契約だけを結び付けるルートの外で使っている'),
        };
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'start_date' => ContractRequest::DATE_RULES,
            'end_date' => ContractRequest::DATE_RULES,
            ...ContractRequest::termRules(),
        ];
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
    public function attributes(): array
    {
        return [
            'start_date' => '新しい条件の開始日',
            'end_date' => '新しい終了日',
            ...ContractRequest::termAttributes(),
        ];
    }
}
