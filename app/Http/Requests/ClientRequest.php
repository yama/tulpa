<?php

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * クライアントの登録と編集の入力（ExecPlan 011 U2）。
 *
 * - 権限は入力の検査の前に Policy で判定する（登録は create、編集はルートのクライアントの update）
 * - 確かめるのは型と列の上限だけ（ExecPlan 011 の Decision Log）。文字列の列は255文字、text の列は16000文字
 */
final class ClientRequest extends FormRequest
{
    /** 文字列（varchar）の列の上限 */
    public const STRING_MAX = 255;

    /** text の列の上限。4バイトの文字だけでも text（65535バイト）に収まる長さ */
    public const TEXT_MAX = 16000;

    public function authorize(): Response
    {
        $client = $this->route('client');

        return $client instanceof Client
            ? Gate::inspect('update', $client)
            : Gate::inspect('create', Client::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::STRING_MAX],
            'address' => ['nullable', 'string', 'max:'.self::STRING_MAX],
            'notes' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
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
}
