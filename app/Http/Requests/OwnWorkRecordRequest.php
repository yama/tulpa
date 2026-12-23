<?php

namespace App\Http\Requests;

use App\Models\WorkRecord;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * ルートの稼働記録1件を変える入力（閉じる・直す）が共通で使う、記録の取り出しと権限（ExecPlan 015 U2・U3）。
 * 本人の記録か（WorkRecordPolicy::update）は、欄の検査より先に見る。他人の記録と無い記録は、送った値にかかわらず 404
 */
abstract class OwnWorkRecordRequest extends FormRequest
{
    private ?WorkRecord $record = null;

    public function authorize(): Response
    {
        return Gate::inspect('update', $this->workRecord());
    }

    /**
     * ルートの区間（無ければ 404）
     */
    public function workRecord(): WorkRecord
    {
        return $this->record ??= WorkRecord::query()->withContractNames()->whereKey($this->route('workRecord'))->firstOrFail();
    }

    /**
     * @return array<string, list<string>>
     */
    abstract public function rules(): array;
}
