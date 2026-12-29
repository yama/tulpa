{{-- 初回連絡の今の記録（ExecPlan 028 U3。詳細と、記録・修正の画面で共通）。<x-description-list> の中に入れる --}}
@if ($lead->first_contacted_at === null)
    <x-description-list.item term="初回連絡">未実施</x-description-list.item>
@else
    <x-description-list.item term="初回連絡の日時">{{ \App\View\EngineerLeadDisplay::dateTime($lead->first_contacted_at) }}</x-description-list.item>
    <x-description-list.item term="初回連絡の手段">{{ $lead->first_contact_method?->label() }}</x-description-list.item>
@endif
