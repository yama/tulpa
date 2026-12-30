<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\View\ReturnsToOwnScreen;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * クライアントの登録と編集の入力（ExecPlan 011 U2）。
 *
 * - 権限は入力の検査の前に Policy で判定する（ルートにクライアントが無ければ create、あれば update、ほかの値は例外）
 * - 確かめるのは型と列の上限だけ（ExecPlan 011 の Decision Log）。文字列の列は255文字、text の列は16000文字
 */
final class ClientRequest extends FormRequest
{
    use ReturnsToOwnScreen;

    /** 文字列（varchar）の列の上限 */
    public const STRING_MAX = 255;

    /** text の列の上限。4バイトの文字だけでも text（65535バイト）に収まる長さ */
    public const TEXT_MAX = 16000;

    public function authorize(): Response
    {
        // 登録のルートにはクライアントが無く、編集のルートには結び付けたクライアントがある。ほかの値は使い方の誤りなので、
        // 登録の判定に落とさず例外にする
        $client = $this->route('client');

        return match (true) {
            $client === null => Gate::inspect('create', Client::class),
            $client instanceof Client => Gate::inspect('update', $client),
            default => throw new LogicException('ClientRequest を、クライアントを結び付けないルートで使っている'),
        };
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::STRING_MAX],
            // 任意の欄も present でキーを求める（空は null で送る）。キーを省いた編集で、その列が黙って今の値のまま残らないようにする
            // （ProjectRequest と揃える。ExecPlan 011 U3）
            'address' => ['present', 'nullable', 'string', 'max:'.self::STRING_MAX],
            'notes' => ['present', 'nullable', 'string', 'max:'.self::TEXT_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'クライアント名',
            'address' => '住所',
            'notes' => '社内用メモ',
        ];
    }

    /**
     * 検査に通らないときは、送った画面へ戻す（直前の URL に左右されない）。操作が断ったときにコントローラーが戻す先も、同じ画面にする
     */
    protected function getRedirectUrl(): string
    {
        $client = $this->route('client');

        return $client === null ? route('agent.clients.create') : route('agent.clients.edit', $client);
    }
}
