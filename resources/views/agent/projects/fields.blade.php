{{-- 案件の登録と編集の入力欄（ExecPlan 011 U3）。$project は編集のときだけ渡す。上限は ProjectRequest と揃える --}}
<x-input name="title" label="案件名" type="text" :value="$project?->title" required maxlength="255" />
<x-textarea name="description" label="概要" :value="$project?->description" maxlength="16000" />
<x-textarea name="skills" label="必要スキル" :value="$project?->skills" maxlength="16000" />
<x-input name="rate_min" label="単価レンジの下限（円・月額・税抜）" type="number" :value="$project?->rate_min" min="0" max="4294967295" inputmode="numeric" />
<x-input name="rate_max" label="単価レンジの上限（円・月額・税抜）" type="number" :value="$project?->rate_max" min="0" max="4294967295" inputmode="numeric" />
<x-input name="location" label="勤務地" type="text" :value="$project?->location" maxlength="255" />
<x-input name="utilization_rate" label="稼働率（%）" type="number" :value="$project?->utilization_rate" min="1" max="255" inputmode="numeric" />
<x-select
    :name="\App\View\ProjectDisplay::STATE_FIELD"
    label="状態"
    :options="\App\View\ProjectDisplay::stateOptions()"
    :value="\App\View\ProjectDisplay::stateValue($project)"
    placeholder="選んでください"
    required
/>
