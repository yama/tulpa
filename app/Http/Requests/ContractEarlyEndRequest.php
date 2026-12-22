<?php

namespace App\Http\Requests;

use App\Models\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * 契約の途中終了の入力（ExecPlan 011 U5。project-contract-lifecycle.md「4.3」）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートに契約だけがあれば update、ほかは例外）
 * - 確かめるのは日付の形だけ。新しい終了日が開始日以降で今の終了日より前なことは、操作（EndContractEarly）が確かめ、
 *   その例外の文を出す
 */
final class ContractEarlyEndRequest extends FormRequest
{
    public function authorize(): Response
    {
        $contract = $this->route('contract');

        return match (true) {
            $contract instanceof Contract && $this->route('project') === null => Gate::inspect('update', $contract),
            default => throw new LogicException('ContractEarlyEndRequest を、契約だけを結び付けるルートの外で使っている'),
        };
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'end_date' => ContractRequest::DATE_RULES,
        ];
    }

    public function endDate(): CarbonImmutable
    {
        return ContractRequest::dateOf($this, 'end_date');
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'end_date' => '途中終了の日',
        ];
    }
}
