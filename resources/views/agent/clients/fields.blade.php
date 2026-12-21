{{-- クライアントの登録と編集の入力欄（ExecPlan 011 U2）。$client は編集のときだけ渡す --}}
<x-input name="name" label="クライアント名" type="text" :value="$client?->name" required maxlength="255" />
<x-input name="address" label="住所" type="text" :value="$client?->address" maxlength="255" autocomplete="street-address" />
<x-textarea name="notes" label="社内用メモ" :value="$client?->notes" maxlength="16000" />
