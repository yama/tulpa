{{-- 面談メモ1件の中身（ExecPlan 029 U3。詳細と、本文を消す前の確認で共通）。<x-description-list> の中に入れる --}}
<x-description-list.item term="書いた人">{{ $note->author->name }}</x-description-list.item>
<x-description-list.item term="書いた日時">{{ \App\View\EngineerLeadDisplay::dateTime($note->logged_at) }}</x-description-list.item>
<x-description-list.item term="本文" multiline>{{ $note->content }}</x-description-list.item>
