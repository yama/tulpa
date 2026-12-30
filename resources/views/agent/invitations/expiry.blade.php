{{-- 招待中の人の項目の並びに足す、登録リンクの期限（ExecPlan 023 U2、024 U2） --}}
<x-description-list.item term="リンクの期限">{{ $invitation->expires_at->format('Y-m-d H:i') }}{{ $invitation->isExpired() ? '（期限切れ）' : '' }}</x-description-list.item>
