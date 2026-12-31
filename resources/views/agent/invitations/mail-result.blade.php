{{-- 招待中の人の項目の並びに足す、登録リンクのメールの結果（ExecPlan 035 U3）。再発行できる人の画面だけに出す（オーナーの会社をまたぐ一覧には出さない。access-control-and-roles.md「6.17」） --}}
<x-description-list.item term="登録リンクのメール">{{ \App\View\InvitationDisplay::mailResult($invitation) }}</x-description-list.item>
