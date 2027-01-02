<?php

namespace App\Http\Requests;

use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\Project;
use App\View\ProjectDisplay;
use App\View\ReturnsToOwnScreen;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * 案件の登録と編集の入力（ExecPlan 011 U3）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートに案件があれば update、無くクライアントがあれば create、ほかは例外）
 * - 持ち主（client_id）は本文から取らない。登録はルートのクライアントに結び、編集はクライアントを変えない（ProjectController）
 * - 型と列の上限（ExecPlan 011 の Decision Log）に加えて、案件の値の規則（project-contract-lifecycle.md「3」）を確かめる:
 *   稼働率は1以上（上限は列の 255）、単価レンジは両方あるとき下限が上限以下
 */
final class ProjectRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 単価レンジの列（unsignedInteger）の下限。業務の規則ではなく保存の制約（負の値を保存できない） */
    public const RATE_MIN = 0;

    /** 単価レンジの列（unsignedInteger）の上限。業務の規則ではなく保存の制約 */
    public const RATE_MAX = 4294967295;

    /** 稼働率の下限（project-contract-lifecycle.md「3」の規則） */
    public const UTILIZATION_RATE_MIN = 1;

    /** 稼働率の列（unsignedTinyInteger）の上限。業務の規則ではなく保存の制約 */
    public const UTILIZATION_RATE_MAX = 255;

    /** 単価レンジの下限が上限より大きいときの誤りの文 */
    public const RATE_RANGE_MESSAGE = '単価レンジの下限は、上限以下で入力してください。';

    public function authorize(): Response
    {
        // 登録のルートにはクライアントだけ、編集のルートには案件だけがある。ほかの形は使い方の誤りなので例外にする
        $project = $this->route('project');
        $client = $this->route('client');

        return match (true) {
            $project instanceof Project && $client === null => Gate::inspect('update', $project),
            $project === null && $client instanceof Client => Gate::inspect('create', Project::class),
            default => throw new LogicException('ProjectRequest を、案件かクライアントの一方だけを結び付けるルートの外で使っている'),
        };
    }

    /**
     * @return array<string, list<string|Enum>>
     */
    public function rules(): array
    {
        // 任意の欄も present でキーを求める（空は null で送る）。キーを省いた編集は、validated() に無い列が今の値のまま残り、
        // 単価レンジの比べを素通りして下限 > 上限を保存できてしまうため（U3 の独立レビュー）
        $rate = ['bail', 'present', 'nullable', 'integer', 'min:'.self::RATE_MIN, 'max:'.self::RATE_MAX];

        return [
            'title' => ['required', 'string', 'max:'.ClientRequest::STRING_MAX],
            'description' => ['present', 'nullable', 'string', 'max:'.ClientRequest::TEXT_MAX],
            'skills' => ['present', 'nullable', 'string', 'max:'.ClientRequest::TEXT_MAX],
            'rate_min' => $rate,
            'rate_max' => $rate,
            'location' => ['present', 'nullable', 'string', 'max:'.ClientRequest::STRING_MAX],
            'utilization_rate' => ['bail', 'present', 'nullable', 'integer', 'min:'.self::UTILIZATION_RATE_MIN, 'max:'.self::UTILIZATION_RATE_MAX],
            'commercial_flow' => ['present', 'nullable', 'string', 'max:'.ClientRequest::STRING_MAX],
            ProjectDisplay::STATE_FIELD => ['required', Rule::enum(ProjectStatus::class)],
        ];
    }

    /**
     * 単価レンジの下限と上限を比べる。どちらかが空か、どちらかに誤りがあれば比べない（その欄の誤りの文が先に出る）。
     * 下限 > 上限なら、両方の欄に同じ文を付ける（どちらを直してもよい）
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['rate_min', 'rate_max'])) {
                    return;
                }

                if ($this->filled('rate_min') && $this->filled('rate_max') && $this->integer('rate_min') > $this->integer('rate_max')) {
                    $validator->errors()->add('rate_min', self::RATE_RANGE_MESSAGE);
                    $validator->errors()->add('rate_max', self::RATE_RANGE_MESSAGE);
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ProjectDisplay::STATE_FIELD.'.required' => '状態を選んでください。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => '案件名',
            'description' => '概要',
            'skills' => '必要スキル',
            'rate_min' => '単価レンジの下限',
            'rate_max' => '単価レンジの上限',
            'location' => '勤務地',
            'utilization_rate' => '稼働率',
            'commercial_flow' => '商流',
            ProjectDisplay::STATE_FIELD => '状態',
        ];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        $project = $this->route('project');

        return $project === null
            ? route('agent.clients.projects.create', $this->route('client'))
            : route('agent.clients.projects.edit', $project);
    }
}
