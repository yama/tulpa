// 差戻しの通知を出すことと、押されたことだけを扱う（ExecPlan 037。access-control-and-roles.md「6.19」）。
// 画面と業務のデータをキャッシュしない。文はここに固定で持ち、届いた中身は読まない（中身が空でも壊れていても、同じ通知になる）

self.addEventListener('push', (event) => {
    event.waitUntil(self.registration.showNotification('差戻しがあります', {
        lang: 'ja',
        icon: new URL('app-icons/icon-192.png', self.registration.scope).href,
        // 前の通知が残っていれば、1つにまとめる
        tag: 'work-report-returned',
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    // 番号の無い入口。サブディレクトリに置いたときは、その中の入口になる
    event.waitUntil(self.clients.openWindow(self.registration.scope));
});
