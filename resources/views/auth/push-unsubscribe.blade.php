{{--
    ログアウトの直後のログイン画面で、このブラウザの差戻しの通知の購読を解く（ExecPlan 037 U3。access-control-and-roles.md「6.19」）。
    配信サービスに預けてある通知が、ログアウトの後に出るのを減らす補助。登録はサーバーが消してあるので、失敗しても何も出さず、ログインの邪魔をしない
--}}
<div hidden x-data="{
    async init() {
        try {
            const worker = await navigator.serviceWorker.getRegistration({{ Js::from(request()->getBasePath().'/') }});
            await (await worker?.pushManager.getSubscription())?.unsubscribe();
        } catch {
            // 使えないブラウザか、購読を解けなかった
        }
    },
}"></div>
