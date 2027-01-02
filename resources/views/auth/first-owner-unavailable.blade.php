{{-- 最初のオーナーを、今は画面から作れないときの案内（ExecPlan 043）。reason は理由、steps は直し方 --}}
<x-layouts::guest :title="'最初のオーナーを作る - '.config('app.name')" heading="最初のオーナーを作る">
    <x-form-error name="reason" :text="$reason" />
    @if ($steps !== [])
        <x-message-list :items="$steps" />
    @endif
    <p><x-link :href="route('first-owner.create')">開き直す</x-link></p>
    <p>サーバーの端末を使えるときは、php artisan tulpa:create-owner でも作れます。</p>
</x-layouts::guest>
