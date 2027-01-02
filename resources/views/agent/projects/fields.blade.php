{{-- 案件の登録と編集の入力欄（ExecPlan 011 U3）。$project は編集のときだけ渡す。上限と下限の数は ProjectRequest・ClientRequest の定数から渡す --}}
<x-input name="title" label="案件名" type="text" :value="$project?->title" required :maxlength="\App\Http\Requests\ClientRequest::STRING_MAX" />
<x-textarea name="description" label="概要" :value="$project?->description" :maxlength="\App\Http\Requests\ClientRequest::TEXT_MAX" />
<x-textarea name="skills" label="必要スキル" :value="$project?->skills" :maxlength="\App\Http\Requests\ClientRequest::TEXT_MAX" />
<x-input name="rate_min" label="単価レンジの下限（円・月額・税抜）" type="number" :value="$project?->rate_min" :min="\App\Http\Requests\ProjectRequest::RATE_MIN" :max="\App\Http\Requests\ProjectRequest::RATE_MAX" inputmode="numeric" />
<x-input name="rate_max" label="単価レンジの上限（円・月額・税抜）" type="number" :value="$project?->rate_max" :min="\App\Http\Requests\ProjectRequest::RATE_MIN" :max="\App\Http\Requests\ProjectRequest::RATE_MAX" inputmode="numeric" />
<x-input name="location" label="勤務地" type="text" :value="$project?->location" :maxlength="\App\Http\Requests\ClientRequest::STRING_MAX" />
<x-input name="utilization_rate" label="稼働率（%）" type="number" :value="$project?->utilization_rate" :min="\App\Http\Requests\ProjectRequest::UTILIZATION_RATE_MIN" :max="\App\Http\Requests\ProjectRequest::UTILIZATION_RATE_MAX" inputmode="numeric" />
<x-input name="commercial_flow" label="商流" type="text" :value="$project?->commercial_flow" :maxlength="\App\Http\Requests\ClientRequest::STRING_MAX" hint="間に入る会社を、クライアントに近い順に書きます（例: 元請けの会社 → 自社）。" />
<x-select
    :name="\App\View\ProjectDisplay::STATE_FIELD"
    label="状態"
    :options="\App\View\ProjectDisplay::stateOptions()"
    :value="\App\View\ProjectDisplay::stateValue($project)"
    placeholder="選んでください"
    required
/>
