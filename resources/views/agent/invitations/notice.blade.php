{{-- 招待中の人の並びの上に出す、再発行の説明（ExecPlan 023 U2、024 U2）。リンクを出せない設定では、その理由（App\Services\LinkIssuance） --}}
@if ($linkRefusal !== null)
    <x-form-error name="link" :text="$linkRefusal" />
    <p>それまでは再発行できません。渡した登録リンクは、期限まで使えます。取り消すと、使えなくなります。</p>
@else
    <p>登録リンクを見失ったときや期限が切れたときは、再発行できます。再発行するか取り消すと、前のリンクは使えなくなります。</p>
@endif
