{{--
    差戻しの通知を、この端末で受け取るかの設定（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。$pushSetting は App\View\PushSetting。
    - 開いただけでは、許しを求めず、Service Worker も登録しない。どちらも「この端末で受け取る」を押したときだけ
    - 使えるかはブラウザにしか分からないので、画面の中で見分ける。設定やアプリを切り替えて戻ってきたときも見直す（focus）
    - 登録を送るのは fetch。断られたら、ブラウザの側の購読も解く。送った後は画面を開き直し、結果はサーバーが出す
    - ブラウザや通信が答えないまま（許しの画面を出さずに待つブラウザもある）でも、時間で切って、もう一度押せるようにする。切った後に届いた購読は解く
    - やめる操作はふつうのフォームなので、JavaScript が動かなくても送れる。動けば、ブラウザの側の購読を先に解く（失敗しても送る）
    - 誤りの文は x-live-error で伝える。応答の状態の番号は見ない（英語の名前をここに書くと、同じ名前の部品が CSS に入る。App\View\Notice）
--}}
@php($basePath = request()->getBasePath())
<x-section heading="差戻しの通知">
    <x-card>
        <div x-data="{
            state: '',
            message: '',
            busy: false,
            attempt: 0,
            scope: {{ Js::from($basePath.'/') }},
            serverKey: {{ Js::from($pushSetting->publicKey) }},
            registered: {{ Js::from($pushSetting->endpointHash) }},
            failed: '登録できませんでした。この画面を開き直してから、もう一度押してください。',
            init() { this.check() },
            within(seconds, promise) {
                return Promise.race([promise, new Promise((resolve, reject) => setTimeout(() => reject(new Error('timeout')), seconds * 1000))]);
            },
            async check() {
                if (this.busy) return;
                const state = await this.detect();
                if (! this.busy) this.state = state;
            },
            async detect() {
                if (! (window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window)) {
                    const isApple = /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
                    const isAdded = navigator.standalone === true || matchMedia('(display-mode: standalone)').matches;
                    return isApple && ! isAdded ? 'not-added' : 'unsupported';
                }
                if (Notification.permission === 'denied') return 'denied';
                if (this.registered === null || Notification.permission !== 'granted') return 'ready';
                const subscription = await this.within(10, this.subscription()).catch(() => null);
                return subscription !== null && await this.fingerprint(subscription.endpoint) === this.registered ? 'receiving' : 'ready';
            },
            async subscription() {
                const worker = await navigator.serviceWorker.getRegistration(this.scope);
                return worker ? await worker.pushManager.getSubscription() : null;
            },
            async fingerprint(text) {
                const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
                return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
            },
            encode(buffer) {
                return btoa(String.fromCharCode(...new Uint8Array(buffer))).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
            },
            decode(text) {
                return Uint8Array.from(atob(text.replaceAll('-', '+').replaceAll('_', '/')), (character) => character.charCodeAt(0));
            },
            async receive() {
                const attempt = ++this.attempt;
                this.busy = true;
                this.message = '';
                let subscription = null;
                try {
                    const permission = await this.within(60, Notification.requestPermission()).catch(() => 'unanswered');
                    if (permission === 'granted') {
                        const subscribing = this.subscribe();
                        subscription = await this.within(30, subscribing).catch((error) => {
                            subscribing.then((late) => this.attempt === attempt && late.unsubscribe()).catch(() => null);
                            throw error;
                        });
                        if (await this.send(subscription)) return;
                    } else if (permission === 'denied') {
                        this.state = 'denied';
                    } else if (permission === 'unanswered') {
                        this.message = '通知を許す答えを確かめられませんでした。許しの画面が出ていれば答えてから、もう一度「この端末で受け取る」を押せます。';
                    } else {
                        this.message = '許しの画面が閉じられたので、まだ受け取る設定になっていません。もう一度「この端末で受け取る」を押せます。';
                    }
                } catch {
                    this.message = this.failed;
                }
                if (subscription !== null) await this.within(10, subscription.unsubscribe()).catch(() => null);
                this.busy = false;
            },
            async subscribe() {
                const worker = await navigator.serviceWorker.register(this.scope + 'push-worker.js', { scope: this.scope });
                await navigator.serviceWorker.ready;
                const subscription = await worker.pushManager.getSubscription();
                if (subscription !== null) {
                    if (this.encode(subscription.options.applicationServerKey) === this.serverKey) return subscription;
                    await subscription.unsubscribe();
                }
                return await worker.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.decode(this.serverKey) });
            },
            async send(subscription) {
                const { endpoint, keys } = subscription.toJSON();
                const response = await fetch({{ Js::from($basePath.route('engineer.profile.push.store', [], false)) }}, {
                    method: 'POST',
                    redirect: 'error',
                    signal: AbortSignal.timeout(30000),
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }} },
                    body: JSON.stringify({ endpoint, p256dh: keys.p256dh, auth: keys.auth, server_key: this.encode(subscription.options.applicationServerKey) }),
                });
                if (response.ok) {
                    location.reload();
                    return true;
                }
                this.message = (await response.json().catch(() => ({}))).refusal ?? this.failed;
                return false;
            },
            async stop(form) {
                this.busy = true;
                const unsubscribed = this.subscription().then((subscription) => subscription?.unsubscribe());
                await Promise.race([unsubscribed, new Promise((resolve) => setTimeout(resolve, 3000))]).catch(() => null);
                form.submit();
            },
        }" x-on:focus.window="check()" x-on:pageshow.window="if ($event.persisted) location.reload()">
            <x-stack>
                <p>稼働報告が差し戻されたときに、この端末に通知を出せます。出る文は「差戻しがあります」だけで、会社名や差戻しの理由は出ません。</p>
                <p>通知は、Google か Apple のサーバーを通って届きます。</p>
                <p>通知を受け取らなくても、差戻しがあることはホームで分かります。</p>
                <p>ほかの人と一緒に使う端末では、受け取らないでください。</p>
                @if (! app()->isProduction())
                    <p>この環境では、受け取る設定にしても、通知は送られません（送るのは本番の環境だけです）。</p>
                @endif

                <div aria-live="polite">
                    <p x-show="false">この画面の JavaScript が動かないので、受け取る設定を始められません。ブラウザの設定で JavaScript を動かしてから、この画面を開き直してください。</p>
                    <template x-if="state === 'ready'">
                        <p>この端末では、受け取っていません。</p>
                    </template>
                    <template x-if="state === 'receiving'">
                        <p>この端末で、受け取っています。</p>
                    </template>
                    <template x-if="state === 'denied'">
                        <p>この端末の設定で、通知が断られています。受け取るには、ブラウザか端末の設定でこのサイトの通知を許してから、この画面に戻ってください。</p>
                    </template>
                    <template x-if="state === 'not-added'">
                        <p>iPhone と iPad では、ホーム画面に追加したアイコンから開いたときだけ受け取れます。下の「ホーム画面に追加」の手順で追加し、そのアイコンから開いて、この画面で選んでください。</p>
                    </template>
                    <template x-if="state === 'unsupported'">
                        <p>このブラウザは、差戻しの通知に対応していません。</p>
                    </template>
                </div>

                <x-live-error name="push" message="message" />

                <template x-if="state === 'ready'">
                    <p><x-button type="button" x-on:click="receive()" x-bind:disabled="busy">この端末で受け取る</x-button></p>
                </template>
                @if ($pushSetting->endpointHash !== null)
                    <form method="POST" action="{{ route('engineer.profile.push.destroy') }}" x-show="state === 'receiving'" x-on:submit.prevent="stop($el)">
                        @csrf
                        @method('DELETE')
                        <x-button x-bind:disabled="busy">この端末で受け取るのをやめる</x-button>
                    </form>
                @endif
                @if ($pushSetting->count > 0)
                    <p>受け取る設定にした端末は、{{ $pushSetting->count }} 台です（{{ \App\Models\PushSubscription::MAX_PER_USER }} 台まで）。</p>
                    <form method="POST" action="{{ route('engineer.profile.push.destroy-all') }}" x-on:submit.prevent="stop($el)">
                        @csrf
                        @method('DELETE')
                        <x-button variant="secondary" x-bind:disabled="busy">すべての端末でやめる</x-button>
                    </form>
                @endif
            </x-stack>
        </div>
    </x-card>
</x-section>
