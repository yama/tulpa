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
 * 契約の登録の入力（ExecPlan 011 U4）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートに案件だけがあれば create、ほかは例外）
 * - 案件（project_id）は本文から取らない。登録はルートの案件に結ぶ（ContractController）
 * - 確かめるのは型と列の上限だけ（ExecPlan 011 の Decision Log）。契約の規則（終了日は開始日以降、単価は1円以上、精算幅は
 *   両方か両方空で下限は上限以下、0以上、重なりと暦月）は操作（RegisterContract・ContractRules）が確かめ、その例外の文を出す
 */
final class ContractRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 単価の列（unsignedInteger）の上限。業務の規則ではなく保存の制約 */
    public const RATE_MAX = 4294967295;

    /** 精算幅と支払いサイトの列（unsignedSmallInteger）の上限。業務の規則ではなく保存の制約 */
    public const SMALL_MAX = 65535;

    /** 日付の欄の形（入力欄の type="date" が送る形） */
    public const DATE_FORMAT = 'Y-m-d';

    /** 日付の欄の規則（登録・条件の変更・途中終了・開始前の修正で共通） */
    public const DATE_RULES = ['bail', 'required', 'string', 'date_format:'.self::DATE_FORMAT];

    /** 操作が規則に反して拒否したときの誤りの文のキー（欄に結び付かない誤り） */
    public const RULE_ERROR = 'contract';

    public function authorize(): Response
    {
        // 登録のルートには案件だけがある。ほかの形は使い方の誤りなので例外にする（条件の変更と途中終了は ContractTermsRequest・ContractEarlyEndRequest、開始前の修正は ContractCorrectionRequest）
        $project = $this->route('project');

        return match (true) {
            $project instanceof Project && $this->route('contract') === null => Gate::inspect('create', Contract::class),
            default => throw new LogicException('ContractRequest を、案件だけを結び付けるルートの外で使っている'),
        };
    }

    /**
     * @return array<string, list<string|Enum|Exists>>
     */
    public function rules(): array
    {
        return self::contractRules();
    }

    /**
     * エンジニア・当事者の組み合わせ・期間・条件の値の欄の規則（登録と開始前の修正で共通。ExecPlan 011 U6）
     *
     * @return array<string, list<string|Enum|Exists>>
     */
    public static function contractRules(): array
    {
        return [
            'engineer_id' => ['bail', 'required', 'integer', Rule::exists(Engineer::class, 'id')],
            'contract_party_type' => ['required', Rule::enum(ContractPartyType::class)],
            'start_date' => self::DATE_RULES,
            'end_date' => self::DATE_RULES,
            ...self::termRules(),
        ];
    }

    /**
     * 条件の値の欄の規則（登録と条件の変更で共通。ExecPlan 011 U5）。型と列の上限だけ
     *
     * @return array<string, list<string>>
     */
    public static function termRules(): array
    {
        return [
            // 下限（単価は1円以上、精算幅と支払いサイトは0以上）は契約の規則なので、操作の文で拒否する
            'rate' => ['bail', 'required', 'integer', 'max:'.self::RATE_MAX],
            // 精算幅は任意の欄。present でキーを求める（空は null で送る。ExecPlan 011 の Decision Log）
            'settlement_min' => ['bail', 'present', 'nullable', 'integer', 'max:'.self::SMALL_MAX],
            'settlement_max' => ['bail', 'present', 'nullable', 'integer', 'max:'.self::SMALL_MAX],
            'payment_terms_days' => ['bail', 'required', 'integer', 'max:'.self::SMALL_MAX],
        ];
    }

    /**
     * 条件の値の欄の名前（登録と条件の変更で共通）
     *
     * @return array<string, string>
     */
    public static function termAttributes(): array
    {
        return [
            'rate' => '単価',
            'settlement_min' => '精算幅の下限',
            'settlement_max' => '精算幅の上限',
            'payment_terms_days' => '支払いサイト',
        ];
    }

    /**
     * 入力の条件の値（検査を通った後に呼ぶ。登録と条件の変更で共通）
     */
    public static function termsOf(FormRequest $request): ContractTerms
    {
        return new ContractTerms(
            rate: $request->integer('rate'),
            settlementMin: $request->filled('settlement_min') ? $request->integer('settlement_min') : null,
            settlementMax: $request->filled('settlement_max') ? $request->integer('settlement_max') : null,
            paymentTermsDays: $request->integer('payment_terms_days'),
        );
    }

    /**
     * 入力の日付（検査を通った後に呼ぶ。DATE_RULES で確かめた欄）
     */
    public static function dateOf(FormRequest $request, string $key): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!'.self::DATE_FORMAT, $request->string($key)->toString());

        return $date instanceof CarbonImmutable ? $date : throw new LogicException("検査を通る前に {$key} を読んだ");
    }

    /**
     * 選んだエンジニア（検査を通った後に呼ぶ。操作が使うのは id だけ）
     */
    public function engineer(): Engineer
    {
        return self::engineerOf($this);
    }

    /**
     * 選んだエンジニア（検査を通った後に呼ぶ。登録と開始前の修正で共通。操作が使うのは id だけ）
     */
    public static function engineerOf(FormRequest $request): Engineer
    {
        return Engineer::query()->findOrFail($request->integer('engineer_id'), ['id']);
    }

    public function partyType(): ContractPartyType
    {
        return self::partyTypeOf($this);
    }

    /**
     * 選んだ当事者の組み合わせ（検査を通った後に呼ぶ。登録と開始前の修正で共通）
     */
    public static function partyTypeOf(FormRequest $request): ContractPartyType
    {
        return $request->enum('contract_party_type', ContractPartyType::class)
            ?? throw new LogicException('検査を通る前に当事者の組み合わせを読んだ');
    }

    public function startDate(): CarbonImmutable
    {
        return self::dateOf($this, 'start_date');
    }

    public function endDate(): CarbonImmutable
    {
        return self::dateOf($this, 'end_date');
    }

    public function terms(): ContractTerms
    {
        return self::termsOf($this);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::contractMessages();
    }

    /**
     * 欄ごとの誤りの文（登録と開始前の修正で共通）
     *
     * @return array<string, string>
     */
    public static function contractMessages(): array
    {
        return [
            'engineer_id.required' => 'エンジニアを選んでください。',
            'contract_party_type.required' => '当事者の組み合わせを選んでください。',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return self::contractAttributes();
    }

    /**
     * 欄の名前（登録と開始前の修正で共通）
     *
     * @return array<string, string>
     */
    public static function contractAttributes(): array
    {
        return [
            'engineer_id' => 'エンジニア',
            'contract_party_type' => '当事者の組み合わせ',
            'start_date' => '開始日',
            'end_date' => '終了日',
            ...self::termAttributes(),
        ];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        return route('agent.clients.contracts.create', $this->route('project'));
    }
}
