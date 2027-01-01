{{-- クライアントの登録と編集の入力欄（ExecPlan 011 U2）。$client は編集のときだけ渡す。上限の数は ClientRequest の定数から渡す。編集では、読み込み直しで前の値が戻らないように、住所の入力の補助を付けない（App\View\OpenedRowField） --}}
<x-input name="name" label="クライアント名" type="text" :value="$client?->name" required :maxlength="\App\Http\Requests\ClientRequest::STRING_MAX" />
<x-input name="address" label="住所" type="text" :value="$client?->address" :maxlength="\App\Http\Requests\ClientRequest::STRING_MAX" :autocomplete="$client === null ? 'street-address' : 'off'" />
<x-textarea name="notes" label="社内用メモ" :value="$client?->notes" :maxlength="\App\Http\Requests\ClientRequest::TEXT_MAX" />
