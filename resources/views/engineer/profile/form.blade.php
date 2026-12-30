{{--
    スキルシートの入力欄（ExecPlan 018 U1・U2）。登録と編集で同じものを使う。$skillSheet は今の内容（登録では null）。
    $initialSkills は、登録の画面だけが渡す「スキル」の最初の値（ExecPlan 034 U2）。
    $openedKey は画面に見せた内容（SaveSkillSheet::openedKey()）で、送った時点の今の内容と違えば、操作が保存を拒否する。
    autocomplete="off" は、読み込み直したときにブラウザが直前の文を入力欄に戻さないようにする（戻すと、$openedKey だけが新しくなり、間に入った
    変更を見せないまま上書きできてしまう）
--}}
@use('App\Http\Requests\ClientRequest')
<form method="POST" action="{{ $action }}" autocomplete="off" novalidate>
    @csrf
    @method($method)
    <input type="hidden" name="{{ \App\Http\Requests\SkillSheetRequest::OPENED_KEY }}" value="{{ $openedKey }}">
    <x-stack>
        <x-textarea name="skills" label="スキル" :value="$skillSheet?->skills ?? $initialSkills ?? null" hint="経験年数と得意領域も書いてください。" :maxlength="ClientRequest::TEXT_MAX" required />
        <x-textarea name="ai_skills" label="AIスキル（任意）" :value="$skillSheet?->ai_skills" hint="使用ツール・活用レベル・具体的な活用事例を書いてください。" :maxlength="ClientRequest::TEXT_MAX" />
        <x-textarea name="experience" label="経験（任意）" :value="$skillSheet?->experience" :maxlength="ClientRequest::TEXT_MAX" />
        <x-button>{{ $submit }}</x-button>
    </x-stack>
</form>
