{{--
    契約の入力欄（ExecPlan 011 U4。U6 の開始前の修正でも使う）。$contract は今の値を出すときだけ渡す。$engineers は選べるエンジニア（user の氏名と
    メールアドレスを読み込んだもの）。上限の数は ContractRequest の定数から渡す。下限などの契約の規則は操作が確かめる
--}}
<x-select
    name="engineer_id"
    label="エンジニア"
    :options="\App\View\ContractDisplay::engineerOptions($engineers)"
    :value="$contract?->engineer_id"
    placeholder="選んでください"
    required
/>
<x-select
    name="contract_party_type"
    label="当事者の組み合わせ"
    :options="\App\View\ContractDisplay::partyTypeOptions()"
    :value="$contract?->contract_party_type->value"
    placeholder="選んでください"
    required
/>
<x-input name="start_date" label="開始日" type="date" :value="$contract?->start_date->toDateString()" required />
<x-input name="end_date" label="終了日" type="date" :value="$contract?->end_date->toDateString()" required />
@include('agent.contracts.term-fields', ['contract' => $contract])
