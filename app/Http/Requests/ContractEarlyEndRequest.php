<?php

namespace App\Http\Requests;

use App\Models\Contract;
use App\View\ReturnsToOwnScreen;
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
    use ReturnsToOwnScreen;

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

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('agent.clients.contracts.early-end.edit', $this->route('contract'));
    }
}
