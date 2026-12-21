{{--
    契約の入力欄（ExecPlan 011 U4）。$contract は今の値を出すときだけ渡す。$engineers は選べるエンジニア（user の氏名と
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
<x-input name="rate" label="単価（円・月額・税抜）" type="number" :value="$contract?->rate" :max="\App\Http\Requests\ContractRequest::RATE_MAX" inputmode="numeric" required />
<p>精算幅は、下限と上限の両方を入れるか、両方とも空にします。空なら、稼働時間で金額が変わらない固定の月額です。</p>
<x-input name="settlement_min" label="精算幅の下限（時間）" type="number" :value="$contract?->settlement_min" :max="\App\Http\Requests\ContractRequest::SMALL_MAX" inputmode="numeric" />
<x-input name="settlement_max" label="精算幅の上限（時間）" type="number" :value="$contract?->settlement_max" :max="\App\Http\Requests\ContractRequest::SMALL_MAX" inputmode="numeric" />
<x-input name="payment_terms_days" label="支払いサイト（月末締めの日数。0 は月末払い）" type="number" :value="$contract?->payment_terms_days" :max="\App\Http\Requests\ContractRequest::SMALL_MAX" inputmode="numeric" required />
